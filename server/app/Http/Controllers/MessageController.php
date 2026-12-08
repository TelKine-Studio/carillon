<?php

namespace App\Http\Controllers;

use App\Actions\CreateMessage;
use App\Actions\RunAbTest;
use App\Audience\Activity;
use App\Audience\Audience;
use App\Http\ComposerInput;
use App\Jobs\DispatchMessage;
use App\Models\ApiKey;
use App\Models\CustomEvent;
use App\Models\Delivery;
use App\Models\Message;
use App\Models\Project;
use App\Models\Subscription;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Messages of a project in the dashboard: list, composer, statistics. */
class MessageController extends Controller
{
    /** Languages offered in the composer (any ISO 639-1 code works in the API). */
    public const LANGUAGES = [
        'en' => 'English', 'fr' => 'Français', 'es' => 'Español', 'pt' => 'Português', 'de' => 'Deutsch',
        'it' => 'Italiano', 'ar' => 'العربية', 'nl' => 'Nederlands', 'zh' => '中文', 'ja' => '日本語', 'ru' => 'Русский', 'tr' => 'Türkçe',
    ];

    public function index(Request $request, Project $project): View
    {
        $this->authorize('view', $project);

        $status = $request->query('status');
        $search = trim((string) $request->query('q'));
        $label = trim((string) $request->query('label'));
        [$period, $from, $to] = $this->period($request);
        // The date of the list: when it left, else when it leaves, else when it was written.
        $date = 'coalesce(started_at, send_after, created_at)';

        // Messages of journeys are reported on their journey, not here.
        $messages = $project->messages()
            ->whereNull('journey_id')
            ->with('author')
            ->when(in_array($status, Message::STATUSES, true), fn ($q) => $q->where('status', $status))
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q
                ->whereContains(['name', 'contents', 'headings', 'labels'], $search)))
            // Stored as JSON: the quotes make it an exact match.
            ->when($label !== '', fn ($q) => $q->whereContains('labels', json_encode($label)))
            ->when($from, fn ($q) => $q->whereRaw("$date >= ?", [$from->utc()->format('Y-m-d H:i:s')]))
            ->when($to, fn ($q) => $q->whereRaw("$date <= ?", [$to->utc()->format('Y-m-d H:i:s')]))
            ->latest()
            ->paginate(20)
            ->withQueryString();

        return view('messages.index', [
            'project' => $project,
            'messages' => $messages,
            'status' => $status,
            'search' => $search,
            'label' => $label,
            'period' => $period,
            'from' => $period === 'custom' ? $from?->toDateString() : null,
            'to' => $period === 'custom' ? $to?->toDateString() : null,
            'labels' => $this->labels($project),
            'counts' => $project->messages()->whereNull('journey_id')->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status'),
        ]);
    }

    /** Periods offered on the list of messages. */
    public const PERIODS = ['today', '7d', '30d', 'month', 'last_month', 'custom'];

    /**
     * The period chosen on the list, as its first and last instants (in the
     * time zone the dates are shown in). A custom period may be open at
     * either end; an unreadable date is ignored.
     *
     * @return array{0: ?string, 1: ?CarbonImmutable, 2: ?CarbonImmutable}
     */
    protected function period(Request $request): array
    {
        $period = in_array($request->query('period'), self::PERIODS, true) ? $request->query('period') : null;
        $today = CarbonImmutable::now(config('app.timezone'));

        $day = function (mixed $value): ?CarbonImmutable {
            if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
                return null;
            }
            $date = CarbonImmutable::createFromFormat('!Y-m-d', $value, config('app.timezone'));

            return $date && $date->format('Y-m-d') === $value ? $date : null;
        };

        [$from, $to] = match ($period) {
            'today' => [$today->startOfDay(), $today->endOfDay()],
            '7d' => [$today->subDays(6)->startOfDay(), $today->endOfDay()],
            '30d' => [$today->subDays(29)->startOfDay(), $today->endOfDay()],
            'month' => [$today->startOfMonth(), $today->endOfMonth()],
            'last_month' => [$today->subMonthNoOverflow()->startOfMonth(), $today->subMonthNoOverflow()->endOfMonth()],
            'custom' => [$day($request->query('from'))?->startOfDay(), $day($request->query('to'))?->endOfDay()],
            default => [null, null],
        };

        // Dates typed the wrong way round still mean that span.
        if ($from && $to && $from->greaterThan($to)) {
            [$from, $to] = [$to->startOfDay(), $from->endOfDay()];
        }

        return [$period, $from, $to];
    }

    public function create(Request $request, Project $project): View
    {
        $this->authorize('send', $project);
        $project->load('credentials');

        // "Duplicate" starts from an existing message, "Use" from a template.
        $source = $request->query('from') && Str::isUuid($request->query('from')) ? $project->messages()->find($request->query('from')) : null;
        $usedTemplate = $request->query('template') && Str::isUuid($request->query('template')) ? $project->templates()->find($request->query('template')) : null;

        return $this->composer($project, $usedTemplate ?? $source, draft: $source?->status === 'draft' ? $source : null, usedTemplate: $usedTemplate);
    }

    /** The composer on a scheduled message: saving replaces it. */
    public function edit(Project $project, Message $message): View|RedirectResponse
    {
        $this->authorize('send', $project);
        abort_unless($message->project_id === $project->id, 404);

        if (! $message->isEditable()) {
            return redirect()->route('projects.messages.show', [$project, $message])->withErrors(['alert' => __('This message can no longer be edited: it has left or was canceled.')]);
        }

        $project->load('credentials');

        return $this->composer($project, $message, editing: $message);
    }

    protected function composer(Project $project, mixed $source, ?Message $draft = null, mixed $usedTemplate = null, ?Message $editing = null): View
    {
        return view('messages.create', [
            'project' => $project,
            'source' => $source,
            'draft' => $draft,
            'editing' => $editing,
            'usedTemplate' => $usedTemplate,
            'templates' => $project->templates()->orderBy('name')->get(['id', 'name', 'headings', 'contents']),
            'segments' => $project->segments()->orderBy('name')->pluck('name'),
            'languages' => self::LANGUAGES,
            'platforms' => $this->platforms($project),
            'busiestHour' => Cache::remember('busiest-hour:'.$project->id, 3600, fn () => Activity::bestHour(DispatchMessage::projectHours($project->id))),
        ]);
    }

    public function store(Request $request, Project $project, CreateMessage $create): RedirectResponse
    {
        $this->authorize('send', $project);

        // Editing a scheduled message: the new version replaces it.
        if (Str::isUuid((string) $request->input('replaces_id'))) {
            return $this->replace($request, $project, $create);
        }

        // A/B test: two versions to a sample, the winner to the rest later.
        if ($request->boolean('ab_enabled') && ! $request->boolean('save_draft')) {
            try {
                $test = app(RunAbTest::class)->start(
                    $project,
                    ComposerInput::fromRequest($request),
                    $this->variantB($request),
                    (int) $request->input('ab_sample'),
                    $request->user(),
                );
            } catch (ValidationException $e) {
                throw ValidationException::withMessages(['alert' => $this->explain($e)]);
            }

            return redirect()->route('projects.ab-tests.show', [$project, $test])->with('status', __('A/B test started: versions A and B are on their way.'))->with('celebrate', true);
        }

        $draft = $request->boolean('save_draft');
        // The draft being edited is replaced by what is sent or saved now.
        $previous = Str::isUuid((string) $request->input('draft_id'))
            ? $project->messages()->where('status', 'draft')->find($request->input('draft_id'))
            : null;

        try {
            $message = $create->handle($project, ComposerInput::fromRequest($request), $request->user(), draft: $draft);
            $previous?->delete();
            if ($labels = Message::cleanLabels($request->input('labels'))) {
                $message->forceFill(['labels' => $labels])->save();
            }

            // Sent from a template: kept for its statistics (the content is the form's).
            if ($template = Str::isUuid((string) $request->input('template_id')) ? $project->templates()->find($request->input('template_id')) : null) {
                $message->forceFill(['template_id' => $template->id])->save();
            }
        } catch (ValidationException $e) {
            throw ValidationException::withMessages(['alert' => $this->explain($e)]);
        }

        if ($draft) {
            return redirect()->route('projects.messages.index', [$project, 'status' => 'draft'])->with('status', __('Draft saved.'));
        }

        return redirect()->route('projects.messages.show', [$project, $message])
            ->with('celebrate', $message->status !== 'scheduled')
            ->with('status', $message->status === 'scheduled'
                ? __('Message scheduled for :date.', ['date' => $message->send_after->setTimezone($request->input('timezone') ?: config('app.timezone'))->isoFormat('LLL')])
                : __('Message on its way to :count devices.', ['count' => number_format($message->recipients, 0, ',', ' ')]));
    }

    /**
     * Saves the new version of a scheduled message and removes the old one.
     *
     * The old one is taken from the schedule first, with the same conditional
     * update as the dispatcher: if its time came meanwhile, one of the two
     * wins and the message never leaves twice. It goes back to the schedule
     * when the new version is refused.
     */
    protected function replace(Request $request, Project $project, CreateMessage $create): RedirectResponse
    {
        $old = $project->messages()->find($request->input('replaces_id'));
        abort_unless($old, 404);

        $taken = $old->isEditable() && Message::query()->whereKey($old->id)->where('status', 'scheduled')
            ->update(['status' => 'canceled', 'canceled_at' => now()]);
        if (! $taken) {
            return redirect()->route('projects.messages.show', [$project, $old])->withErrors(['alert' => __('This message can no longer be edited: it has left or was canceled.')]);
        }

        try {
            $message = $create->handle($project, ComposerInput::fromRequest($request), $request->user());
        } catch (ValidationException $e) {
            Message::query()->whereKey($old->id)->where('status', 'canceled')->update(['status' => 'scheduled', 'canceled_at' => null]);

            throw ValidationException::withMessages(['alert' => $this->explain($e)]);
        } catch (\Throwable $e) {
            Message::query()->whereKey($old->id)->where('status', 'canceled')->update(['status' => 'scheduled', 'canceled_at' => null]);

            throw $e;
        }

        $old->delete();
        // What the form does not carry is kept: the API key and its idempotency
        // key (a retry must not send it again), the template of its statistics.
        $message->forceFill([
            'labels' => Message::cleanLabels($request->input('labels')),
            'api_key_id' => $old->api_key_id,
            'idempotency_key' => $old->idempotency_key,
            'template_id' => $message->template_id ?? $old->template_id,
        ])->save();

        return redirect()->route('projects.messages.show', [$project, $message])
            ->with('celebrate', $message->status !== 'scheduled')
            ->with('status', $message->status === 'scheduled'
                ? __('Message updated: scheduled for :date.', ['date' => $message->send_after->setTimezone($request->input('timezone') ?: config('app.timezone'))->isoFormat('LLL')])
                : __('Message on its way to :count devices.', ['count' => number_format($message->recipients, 0, ',', ' ')]));
    }

    /** Labels of the message, edited from its report. */
    public function labelsUpdate(Request $request, Project $project, Message $message): RedirectResponse
    {
        $this->authorize('send', $project);
        abort_unless($message->project_id === $project->id, 404);

        $request->validate(['labels' => ['nullable', 'string', 'max:300']]);
        $message->forceFill(['labels' => Message::cleanLabels($request->input('labels'))])->save();

        return back()->with('status', __('Labels saved.'));
    }

    /**
     * Labels used by the recent messages, the most used first.
     *
     * @return list<string>
     */
    protected function labels(Project $project): array
    {
        return $project->messages()->whereNull('journey_id')->whereNotNull('labels')->latest()->limit(500)->pluck('labels')
            ->flatten()
            ->countBy()
            ->sortDesc()
            ->keys()
            ->take(12)
            ->all();
    }

    /** Sends the message being written to the test devices only. */
    public function test(Request $request, Project $project, CreateMessage $create): JsonResponse
    {
        $this->authorize('send', $project);

        $devices = $project->subscriptions()->where('is_test', true)->where('enabled', true)->whereNull('invalid_at')->pluck('id')->all();
        if ($devices === []) {
            return response()->json(['error' => __('No test device yet: open a person of your audience and mark their device as a test device.')], 422);
        }

        $input = ComposerInput::fromRequest($request);
        foreach (['included_segments', 'excluded_segments', 'include_aliases', 'include_subscription_ids', 'isIos', 'isAndroid', 'isAnyWeb', 'send_after', 'delayed_option', 'delivery_time_of_day'] as $key) {
            unset($input[$key]);
        }
        $input['include_subscription_ids'] = $devices;
        $input['name'] = trim(__('Test').' · '.($input['name'] ?? ''), ' ·');

        try {
            $message = $create->handle($project, $input, $request->user());
        } catch (ValidationException $e) {
            return response()->json(['error' => $this->explain($e)], 422);
        }
        $message->forceFill(['is_test' => true])->save();

        return response()->json([
            'recipients' => $message->recipients,
            'message' => trans_choice('Test sent to :count device.|Test sent to :count devices.', $message->recipients, ['count' => $message->recipients]),
            'url' => route('projects.messages.show', [$project, $message]),
        ]);
    }

    /** Recipients the current composer settings would reach. */
    public function estimate(Request $request, Project $project, Audience $audience): JsonResponse
    {
        $this->authorize('view', $project);

        try {
            $input = ComposerInput::fromRequest($request);
            $targeting = app(CreateMessage::class)->targeting($input);
            $query = $audience->query($project, $targeting);
            $byType = (clone $query)->select('subscriptions.type', DB::raw('count(*) as total'))->groupBy('subscriptions.type')->pluck('total', 'type');
        } catch (ValidationException $e) {
            return response()->json(['total' => 0, 'error' => $this->explain($e)]);
        }

        return response()->json(['total' => (int) $byType->sum(), 'platforms' => $byType]);
    }

    public function show(Project $project, Message $message): View
    {
        $this->authorize('view', $project);
        abort_unless($message->project_id === $project->id, 404);

        $message->load(['platformStats', 'author']);

        return view('messages.show', [
            'project' => $project,
            'message' => $message,
            'clicks' => $this->clicksPerHour($message),
            // People with an event attributed to this message (direct or influenced).
            'converted' => CustomEvent::query()->where('message_id', $message->id)->whereNotNull('subscriber_id')->distinct()->count('subscriber_id'),
            'conversions' => CustomEvent::query()
                ->where('message_id', $message->id)
                ->selectRaw('name, attribution, count(*) as total, sum(value) as amount')
                ->groupBy('name', 'attribution')
                ->get()
                ->groupBy('name'),
            // Devices of the old app (OneSignal SDK): neither receptions nor clicks come back.
            'legacy' => $message->deliveries()->whereHas('subscription', fn ($q) => $q->where('sdk', Subscription::ONESIGNAL_SDK))->count(),
            'activity' => $this->activityCounts($message),
            'apiKey' => $message->api_key_id ? ApiKey::query()->whereKey($message->api_key_id)->value('name') : null,
            'errors_summary' => $message->deliveries()
                ->whereNotNull('error')
                ->select('error', DB::raw('count(*) as total'))
                ->groupBy('error')
                ->orderByDesc('total')
                ->limit(8)
                ->get(),
        ]);
    }

    /** Tabs of the audience activity, with the query of each. */
    public const ACTIVITY = ['delivered', 'received', 'not_received', 'clicked', 'not_clicked', 'refused', 'failed'];

    /** @return Builder<Delivery> */
    protected function activityQuery(Message $message, string $tab): Builder
    {
        $query = Delivery::query()->where('message_id', $message->id);

        return match ($tab) {
            'received' => $query->whereNotNull('received_at'),
            // Devices of the old app never confirm: they are left out.
            'not_received' => $query->where('status', 'sent')->whereNull('received_at')
                ->whereHas('subscription', fn ($q) => $q->where(fn ($q) => $q->whereNull('sdk')->orWhere('sdk', '!=', Subscription::ONESIGNAL_SDK))),
            'clicked' => $query->whereNotNull('clicked_at'),
            'not_clicked' => $query->where('status', 'sent')->whereNull('clicked_at'),
            'refused' => $query->where('status', 'failed'),
            'failed' => $query->where('status', 'errored'),
            default => $query->where('status', 'sent'),
        };
    }

    /** @return array<string, int> */
    protected function activityCounts(Message $message): array
    {
        return collect(self::ACTIVITY)->mapWithKeys(fn (string $tab) => [$tab => $this->activityQuery($message, $tab)->count()])->all();
    }

    /** One tab of the audience activity: the devices, 25 at a time. */
    public function activity(Request $request, Project $project, Message $message): View
    {
        $this->authorize('view', $project);
        abort_unless($message->project_id === $project->id, 404);
        $tab = in_array($request->query('tab'), self::ACTIVITY, true) ? $request->query('tab') : 'delivered';

        return view('messages.activity', [
            'project' => $project,
            'message' => $message,
            'tab' => $tab,
            'deliveries' => $this->activityQuery($message, $tab)
                ->with('subscription:id,subscriber_id,type,device_model,app_version,test_name', 'subscription.subscriber:id,external_id')
                ->orderByDesc(match ($tab) {
                    'received' => 'received_at',
                    'clicked' => 'clicked_at',
                    default => 'id',
                })
                ->paginate(25, pageName: 'page')
                ->withQueryString(),
        ]);
    }

    /** Every delivery of a message as CSV: who received it, who clicked. */
    public function export(Project $project, Message $message): StreamedResponse
    {
        $this->authorize('view', $project);
        abort_unless($message->project_id === $project->id, 404);

        $name = 'carillon-'.Str::slug(Str::limit($message->label(), 40, '')).'-'.($message->started_at ?? $message->created_at)->format('Y-m-d').'.csv';

        return response()->streamDownload(function () use ($message) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['subscription_id', 'external_id', 'platform', 'device', 'app_version', 'status', 'error', 'sent_at', 'received_at', 'clicked_at'], escape: '\\');
            $message->deliveries()
                ->with('subscription:id,subscriber_id,type,device_model,app_version', 'subscription.subscriber:id,external_id')
                ->orderBy('id')
                ->chunk(1000, function ($deliveries) use ($out) {
                    // Values sent by apps (device model, app version…) cannot become spreadsheet formulas.
                    $cell = fn ($value) => is_string($value) && preg_match('/^[=+\-@\t\r]/', $value) ? "'".$value : $value;
                    foreach ($deliveries as $delivery) {
                        fputcsv($out, array_map($cell, [
                            $delivery->subscription_id,
                            $delivery->subscription?->subscriber?->external_id,
                            $delivery->subscription?->type,
                            $delivery->subscription?->device_model,
                            $delivery->subscription?->app_version,
                            $delivery->status,
                            $delivery->error,
                            $delivery->sent_at?->toIso8601String(),
                            $delivery->received_at?->toIso8601String(),
                            $delivery->clicked_at?->toIso8601String(),
                        ]), escape: '\\');
                    }
                });
            fclose($out);
        }, $name, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * Clicks per hour during the first two days after sending (from the
     * per-device details, kept for the retention period).
     *
     * @return list<array{date: CarbonImmutable, value: int}>
     */
    protected function clicksPerHour(Message $message): array
    {
        $start = $message->started_at ? CarbonImmutable::parse($message->started_at)->startOfHour() : null;
        if (! $start || $message->clicked === 0) {
            return [];
        }

        $hours = (int) min(48, max(1, $start->diffInHours(now()->min($start->addHours(48))) + 1));
        $counts = array_fill(0, $hours, 0);
        $message->deliveries()->whereNotNull('clicked_at')->pluck('clicked_at')->each(function ($at) use ($start, $hours, &$counts) {
            $hour = (int) floor($start->diffInMinutes(CarbonImmutable::parse($at)) / 60);
            if ($hour >= 0 && $hour < $hours) {
                $counts[$hour]++;
            }
        });

        return array_map(fn (int $hour) => ['date' => $start->addHours($hour), 'value' => $counts[$hour]], array_keys($counts));
    }

    public function destroyDraft(Project $project, Message $message): RedirectResponse
    {
        $this->authorize('send', $project);
        abort_unless($message->project_id === $project->id && $message->status === 'draft', 404);
        $message->delete();

        return redirect()->route('projects.messages.index', [$project, 'status' => 'draft'])->with('status', __('Draft deleted.'));
    }

    public function cancel(Project $project, Message $message): RedirectResponse
    {
        $this->authorize('send', $project);
        abort_unless($message->project_id === $project->id, 404);

        if (! $message->isCancelable()) {
            return back()->withErrors(['alert' => __('This message has already been sent.')]);
        }

        $message->forceFill(['status' => 'canceled', 'canceled_at' => now()])->save();

        return back()->with('status', __('Message canceled.'));
    }

    /** Readable message for the API errors shown in the composer. */
    /** Texts of version B, in the language of the first text of the composer. */
    protected function variantB(Request $request): array
    {
        $language = strtolower((string) ($request->input('texts.0.language') ?: 'en'));
        $title = trim((string) $request->input('ab_title'));
        $body = trim((string) $request->input('ab_body'));
        if ($body === '') {
            throw ValidationException::withMessages(['ab_body' => __('Write the text of version B.')]);
        }

        return ['headings' => $title !== '' ? [$language => $title] : null, 'contents' => [$language => $body]];
    }

    protected function explain(ValidationException $e): string
    {
        $message = collect($e->errors())->flatten()->first() ?? __('Invalid message.');

        return match ($message) {
            'All included players are not subscribed' => __('Nobody matches this audience: no subscribed device.'),
            'You must include which players, segments, or tags you wish to send this notification to.' => __('Choose who receives the message.'),
            'Message Notifications must have English language content' => __('Write the text of the message.'),
            default => $message,
        };
    }

    /** @return array<string, array{label: string, icon: string, ready: bool}> */
    protected function platforms(Project $project): array
    {
        return [
            'ios' => ['label' => 'iOS', 'icon' => 'apple', 'ready' => (bool) $project->credential('apns')?->isUsable()],
            'android' => ['label' => 'Android', 'icon' => 'android', 'ready' => (bool) $project->credential('fcm')?->isUsable()],
            'web' => ['label' => 'Web', 'icon' => 'globe-web', 'ready' => (bool) $project->credential('webpush')?->isUsable()],
        ] + array_filter([
            // Shown once set up, or when the audience has such devices.
            'huawei' => ['label' => 'Huawei', 'icon' => 'android', 'ready' => (bool) $project->credential('hms')?->isUsable()],
            'amazon' => ['label' => 'Amazon', 'icon' => 'android', 'ready' => (bool) $project->credential('adm')?->isUsable()],
        ], fn ($platform, $type) => $platform['ready'] || $project->subscriptions()->where('type', $type)->exists(), ARRAY_FILTER_USE_BOTH);
    }
}
