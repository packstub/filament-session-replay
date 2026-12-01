<?php

namespace Packstub\SessionReplay;

use BackedEnum;
use Closure;
use Filament\Contracts\Plugin;
use Filament\Facades\Filament;
use Filament\Panel;
use Filament\Support\Concerns\EvaluatesClosures;
use Filament\View\PanelsRenderHook;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\HtmlString;
use Packstub\SessionReplay\Filament\Livewire\AssistNotifier;
use Packstub\SessionReplay\Filament\Resources\ReplaySessions\ReplaySessionResource;
use Packstub\SessionReplay\Filament\Widgets\ReplayStatsWidget;
use Packstub\SessionReplay\Models\ReplaySession;
use UnitEnum;

/**
 * Session replay in a panel: records the panel's pages (with the panel's own
 * guard and workspace, which the core could not know) and adds the Sessions
 * resource. Register it twice with different options when one panel is
 * recorded and another one is where recordings are watched.
 */
class SessionReplayPlugin implements Plugin
{
    use EvaluatesClosures;

    protected bool|Closure $record = true;

    protected bool|Closure $resource = true;

    protected bool $widget = false;

    /** @var array<string, mixed>|Closure */
    protected array|Closure $properties = [];

    protected ?Closure $impersonatorUsing = null;

    protected ?Closure $userLabelUsing = null;

    protected ?Closure $tenantLabelUsing = null;

    /** @var list<string> */
    protected array $searchPeopleBy = ['name', 'email'];

    protected string|UnitEnum|null $navigationGroup = null;

    protected string|BackedEnum|null $navigationIcon = null;

    protected ?int $navigationSort = null;

    protected ?string $navigationLabel = null;

    protected string $slug = 'session-replays';

    protected bool $scopeToTenant = true;

    protected bool|Closure $assist = true;

    protected bool|Closure $assistNotifications = true;

    public static function make(): static
    {
        return app(static::class);
    }

    public static function get(): static
    {
        $id = app(static::class)->getId();
        $panel = Filament::getCurrentPanel();

        // A relation manager or the action may sit in a panel that did not register the plugin: defaults then.
        if ($panel === null || ! $panel->hasPlugin($id)) {
            return app(static::class);
        }

        /** @var static $plugin */
        $plugin = $panel->getPlugin($id);

        return $plugin;
    }

    public function getId(): string
    {
        return 'packstub-session-replay';
    }

    /** Record this panel's pages. A closure gets the signed-in user: fn (?Model $user): bool. */
    public function record(bool|Closure $condition = true): static
    {
        $this->record = $condition;

        return $this;
    }

    /** Show the Sessions resource in this panel; false for a panel that is only recorded. Evaluated when the panel registers, before any request. */
    public function resource(bool|Closure $condition = true): static
    {
        $this->resource = $condition;

        return $this;
    }

    /** Add the stats widget (recordings, with errors, slow pages over the last seven days) to the panel's dashboard. */
    public function widget(bool $condition = true): static
    {
        $this->widget = $condition;

        return $this;
    }

    /**
     * Extra properties kept on every recording of this panel (the panel id is always there).
     *
     * @param  array<string, mixed>|Closure  $properties
     */
    public function properties(array|Closure $properties): static
    {
        $this->properties = $properties;

        return $this;
    }

    /**
     * Who is impersonating, when it is not Packstub's Account Switcher: fn (): Model|int|string|null. A model is
     * named like a person (viewer.user_label, name, email) in the list and on the watch page; a key is shown as #key.
     */
    public function impersonatorUsing(Closure $callback): static
    {
        $this->impersonatorUsing = $callback;

        return $this;
    }

    /** How a person is named in the table: fn (ReplaySession $session): ?string. */
    public function userLabelUsing(Closure $callback): static
    {
        $this->userLabelUsing = $callback;

        return $this;
    }

    /** How a workspace is named in the table: fn (ReplaySession $session): ?string. The tenant's "name" otherwise. */
    public function tenantLabelUsing(Closure $callback): static
    {
        $this->tenantLabelUsing = $callback;

        return $this;
    }

    /**
     * The columns of the recorded people's tables the search box looks in
     * (name and email by default; a column a table does not have is skipped).
     * [] leaves the search to the person's key alone.
     *
     * @param  list<string>  $columns
     */
    public function searchPeopleBy(array $columns): static
    {
        $this->searchPeopleBy = array_values($columns);

        return $this;
    }

    public function navigationGroup(string|UnitEnum|null $group): static
    {
        $this->navigationGroup = $group;

        return $this;
    }

    public function navigationIcon(string|BackedEnum|null $icon): static
    {
        $this->navigationIcon = $icon;

        return $this;
    }

    public function navigationSort(?int $sort): static
    {
        $this->navigationSort = $sort;

        return $this;
    }

    public function navigationLabel(?string $label): static
    {
        $this->navigationLabel = $label;

        return $this;
    }

    public function slug(string $slug): static
    {
        $this->slug = $slug;

        return $this;
    }

    /** In a panel with tenancy the resource lists the current workspace's recordings; false lists all of them. */
    public function scopeToTenant(bool $condition = true): static
    {
        $this->scopeToTenant = $condition;

        return $this;
    }

    /**
     * Assist in this panel (help requests, Offer help, the live stage), while the core has it on
     * (`session-replay.assist.enabled`). false keeps the panel to recordings.
     */
    public function assist(bool|Closure $condition = true): static
    {
        $this->assist = $condition;

        return $this;
    }

    /** Tell the people who may help about each new request, with a toast (and in the bell with database notifications on). */
    public function assistNotifications(bool|Closure $condition = true): static
    {
        $this->assistNotifications = $condition;

        return $this;
    }

    public function register(Panel $panel): void
    {
        if ($this->evaluate($this->resource)) {
            $panel->resources([ReplaySessionResource::class]);

            // Where a recording is watched (ReplaySession::url(), the log context's link): this panel's page while
            // the core's own pages are off, or they would be empty. An app's SessionReplay::urlUsing() in a
            // provider's boot() runs later and wins.
            app(SessionReplayManager::class)->urlUsing(fn (ReplaySession $session): ?string => $this->watchUrl($panel, $session));
        }

        if ($this->widget) {
            $panel->widgets([ReplayStatsWidget::class]);
        }

        $panel->renderHook(PanelsRenderHook::BODY_END, fn (): HtmlString => $this->recorder());
        $panel->renderHook(PanelsRenderHook::BODY_END, fn (): HtmlString => $this->assistNotifier());
    }

    /**
     * The poller that tells an agent about new help requests, for the panel this plugin was registered on.
     *
     * @internal Rendered by the panel's render hook.
     */
    public function assistNotifier(): HtmlString
    {
        $panel = Filament::getCurrentPanel();

        if ($panel === null || ! $panel->hasPlugin($this->getId()) || $panel->getPlugin($this->getId()) !== $this || ! Filament::auth()->check()) {
            return new HtmlString('');
        }

        if (! AssistNotifier::shouldRender($this)) {
            return new HtmlString('');
        }

        return new HtmlString(Blade::render("@livewire('filament-session-replay.assist-notifier')"));
    }

    public function boot(Panel $panel): void
    {
        //
    }

    /**
     * The core's page while viewer.enabled is on, as without the plugin; otherwise this panel's, when the panel can
     * show the recording (a panel with tenancy needs the recording's workspace in the URL).
     */
    protected function watchUrl(Panel $panel, ReplaySession $session): ?string
    {
        if (config('session-replay.viewer.enabled', true)) {
            return app(SessionReplayManager::class)->route('show', ['session' => $session->getKey()]);
        }

        $tenant = $panel->hasTenancy() ? $session->tenant : null;

        if ($panel->hasTenancy() && ! $tenant instanceof Model) {
            return null;
        }

        return ReplaySessionResource::getUrl('view', ['record' => $session], panel: $panel->getId(), tenant: $tenant);
    }

    /**
     * The recorder's script tags for the current panel, or nothing.
     *
     * @internal Rendered by the panel's render hook.
     */
    public function recorder(): HtmlString
    {
        $panel = Filament::getCurrentPanel();

        // A render hook is global; only the panel this plugin was registered on is recorded by it.
        if ($panel === null || ! $panel->hasPlugin($this->getId()) || $panel->getPlugin($this->getId()) !== $this) {
            return new HtmlString('');
        }

        // Someone watching recordings is not recorded doing it (and a replay never ends up inside a replay).
        if (request()->routeIs(ReplaySessionResource::getRouteBaseName($panel).'.*')) {
            return new HtmlString('');
        }

        $user = Filament::auth()->user();
        $user = $user instanceof Model ? $user : null;

        if (! $this->evaluate($this->record, ['user' => $user])) {
            return new HtmlString('');
        }

        $options = [
            'user' => $user,
            'properties' => ['panel' => $panel->getId()] + (array) $this->evaluate($this->properties, ['user' => $user]),
        ];

        // The panel's workspace when it has Filament tenancy; otherwise the app's SessionReplay::tenantUsing() decides
        // (stancl/tenancy, a subdomain...), as on the app's other pages, instead of a null that would hide it.
        if (($tenant = Filament::getTenant()) !== null) {
            $options['tenant'] = $tenant;
        }

        // Likewise the impersonator: the plugin's rule or the Account Switcher, else SessionReplay::impersonatorUsing().
        if (($impersonator = $this->impersonator()) !== null) {
            $options['impersonator'] = $impersonator;
        }

        return app(SessionReplayManager::class)->recorder($options);
    }

    protected function impersonator(): Model|int|string|null
    {
        if ($this->impersonatorUsing) {
            return ($this->impersonatorUsing)();
        }

        // Packstub's Account Switcher keeps who is impersonating in the session.
        $switcher = 'Packstub\\AccountSwitcher\\AccountSwitcher';

        if (class_exists($switcher) && app()->bound($switcher) && app($switcher)->isImpersonating()) {
            return app($switcher)->impersonator();
        }

        return null;
    }

    public function userLabel(ReplaySession $session): string
    {
        if ($this->userLabelUsing) {
            $label = ($this->userLabelUsing)($session);

            if (is_string($label) && $label !== '') {
                return $label;
            }
        }

        if ($session->user_id === null) {
            return __('Guest');
        }

        return $this->personLabel($session->user, $session->user_id);
    }

    /** Who impersonated the person, named like a person when the recording keeps a model, else #key; null when nobody did. */
    public function impersonatorLabel(ReplaySession $session): ?string
    {
        if ($session->impersonator_id === null) {
            return null;
        }

        return $this->personLabel($session->impersonator_type === null ? null : $session->impersonator, $session->impersonator_id);
    }

    /**
     * viewer.user_label, name or email of the model, whichever is set first; #key without a model or when all are empty.
     *
     * @internal
     */
    public function personLabel(mixed $person, string $key): string
    {
        if ($person instanceof Model) {
            foreach ([config('session-replay.viewer.user_label', 'email'), 'name', 'email'] as $attribute) {
                $label = $person->getAttribute((string) $attribute);

                if (is_scalar($label) && (string) $label !== '') {
                    return (string) $label;
                }
            }
        }

        return '#'.$key;
    }

    public function tenantLabel(ReplaySession $session): ?string
    {
        if ($session->tenant_id === null) {
            return null;
        }

        if ($this->tenantLabelUsing) {
            $label = ($this->tenantLabelUsing)($session);

            if (is_string($label) && $label !== '') {
                return $label;
            }
        }

        $label = $session->tenant?->getAttribute('name');

        return is_scalar($label) && (string) $label !== '' ? (string) $label : '#'.$session->tenant_id;
    }

    /**
     * @internal The readers below serve the resource; configure with the setters above.
     *
     * @return list<string>
     */
    public function getSearchPeopleBy(): array
    {
        return $this->searchPeopleBy;
    }

    public function getNavigationGroup(): string|UnitEnum|null
    {
        return $this->navigationGroup;
    }

    public function getNavigationIcon(): string|BackedEnum|null
    {
        return $this->navigationIcon;
    }

    public function getNavigationSort(): ?int
    {
        return $this->navigationSort;
    }

    public function getNavigationLabel(): ?string
    {
        return $this->navigationLabel;
    }

    public function getSlug(): string
    {
        return $this->slug;
    }

    public function isScopedToTenant(): bool
    {
        return $this->scopeToTenant;
    }

    public function hasAssist(): bool
    {
        return (bool) $this->evaluate($this->assist);
    }

    public function hasAssistNotifications(): bool
    {
        return (bool) $this->evaluate($this->assistNotifications);
    }
}
