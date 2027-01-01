<?php
/*
 * Copyright (c) 2025 iSPA Team - team@ispa.io.
 * SPDX-License-Identifier: AGPL-3.0-only
 * This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
 * See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
 */

namespace Cms\Core\Providers;

use Cms\Core\Agents\Runtime\AgentRunner;
use Cms\Core\Services\Ai\AiTaskRuntime;
use Cms\Core\Agents\Runtime\OpenAiReasoningEngine;
use Cms\Core\Agents\Runtime\NullReasoningEngine;
use Cms\Core\Agents\Runtime\ToolDefinitionFormatter;
use Cms\Core\Agents\Contracts\ReasoningEngineInterface;
use Cms\Core\Agents\Tools\AgentToolRegistry;
use App\Clients\OpenAIClient;
use Cms\Core\Helpers\CacheHelper;
use Cms\Core\Services\Bulk\BulkRegistry;
use Cms\Core\Services\ImageVariantService;
use Cms\Core\Console\SeedModulesCommand;
use Cms\Core\Console\ExportDatabaseTable;
use Cms\Core\Console\EncryptSettingsCommand;
use Cms\Core\Console\SetupCoreModuleCommand;
use Cms\Core\Console\SyncProvinceDataCommand;
use Cms\Core\Console\SyncEmailTemplateCommand;
use Cms\Core\Console\ScanTranslateUsageCommand;
use Cms\Core\Console\SyncModulesDatabaseCommand;
use Cms\Core\Console\SyncModulePermissionsCommand;
use App\Providers\Abstracts\ModuleServiceProvider;
use Cms\Core\Console\GenerateTemplateBladeCommand;
use Cms\Core\Console\ConvertSqlSeederToPhpCommand;
use Cms\Core\Console\SyncModuleTranslationsCommand;
use Cms\Core\Console\GenerateLanguageFilePackCommand;
use Cms\Core\Console\ExportTranslatesToModuleSeederCommand;
use Cms\Core\Console\Commands\AdminI18nAuditCommand;
use Cms\Core\Console\Commands\AdminI18nRecoverCommand;
use Cms\Core\Console\Commands\AiCallLogPruneCommand;
use Cms\Core\Console\Commands\AiCostSpikeCheckCommand;
use Cms\Core\Console\Commands\QueueWatchCommand;
use Cms\Core\Console\Commands\ImageVariantWarmCommand;
use Cms\Core\Console\Commands\MetaNormalizeCommand;
use Cms\Core\Console\Commands\GenerateImportTemplatesCommand;
use Cms\Core\Console\Commands\DeployPreflightCommand;
use Cms\Core\Console\Commands\WidgetCatalogAdoptCommand;
use Cms\Core\Console\Commands\WidgetHubAdoptCommand;
use Cms\Core\Console\Commands\WidgetCatalogVerifyCommand;
use Cms\Core\Console\Commands\WidgetRenderSnapshotCommand;
use Cms\Core\Console\Commands\StatusScanCommand;
use Cms\Core\Console\Commands\EnumUsageScanCommand;
use Cms\Core\Console\Commands\AgenticRunSchedulesCommand;
use Cms\Core\Console\Commands\AgentAnswerPreflightCommand;
use Cms\Core\Console\Commands\AgenticPreflightCommand;
use Cms\Core\Console\Commands\AgenticSyncToolsCommand;
use Cms\Core\Console\Commands\AgenticGrantProfileToolsCommand;
use Cms\Core\Agents\Contracts\AgenticAiProviderInterface;
use Cms\Core\Agents\Contracts\AgenticEmbeddingProviderInterface;
use Cms\Core\Services\Agentic\AgentApprovalService;
use Cms\Core\Services\Agentic\AgenticAiProviderFactory;
use Cms\Core\Services\Agentic\AgenticAuthorization;
use Cms\Core\Services\Agentic\AgentScheduleService;
use Cms\Core\Services\Agentic\AgentRunOperationsService;
use Cms\Core\Services\Agentic\AgenticAdhocDispatchService;
use Cms\Core\Services\Agentic\AgentArtifactApplyService;
use Cms\Core\Services\Agentic\AgentApprovalDiffBuilder;
use Cms\Core\Services\Agentic\AgenticPreflightChecker;
use Cms\Core\Services\Agentic\AgentToolProvisioner;
use Cms\Core\Services\Agentic\NullAgenticAiProvider;
use Cms\Core\Services\Agentic\NullAgenticEmbeddingProvider;
use Cms\Core\Services\Agentic\OpenAiAgenticAiProvider;
use Cms\Core\Services\Agentic\OpenAiAgenticEmbeddingProvider;
use Cms\Core\Services\Ai\AiRuntimeConfigResolver;
use Cms\Core\Services\Ai\AiStructuredExtractionService;
use Cms\Core\Services\Ai\JsonSchemaShapeValidator;
use Cms\Core\Console\Commands\AuditLegacyWidgetsCommand;
use Cms\Core\Console\Commands\AuditStorageReconciliationCommand;
use Cms\Core\Console\Commands\R2BucketListingCommand;
use Cms\Core\Console\Commands\R2EvictLocalCommand;
use Cms\Core\Console\Commands\R2FailuresCommand;
use Cms\Core\Console\Commands\R2HealthCommand;
use Cms\Core\Console\Commands\R2RetryCommand;
use Cms\Core\Console\Commands\R2VerifyCommand;
use Cms\Core\Console\Commands\SyncUploadsToR2Command;
use Cms\Core\Console\Commands\DiscoverUploadStorageObjectsCommand;
use Cms\Core\Console\Commands\ApproveR2ContentChangeCommand;
use Cms\Core\Console\Commands\RetryWidgetArtifactPublicationCommand;
use Cms\Core\Console\Commands\GuardedModuleDisableCommand;
use App\Services\Dashboard\AttentionRegistry;
use Cms\Core\Services\Agentic\AgentApprovalAttentionProvider;
use Cms\Core\Services\Backup\BackupAttentionProvider;

/**
 * Core module service provider: wires routes, events, repositories, commands,
 * views, translations, and configuration merging/publishing.
 * @package Cms\Core\Providers
 */
final class CoreServiceProvider extends ModuleServiceProvider
{
    /**
     * Register the service provider.
     *
     * @return void
     */
    public function register(): void
    {
        $this->app->singleton(\Cms\Core\Admin\Resources\ResourceRegistry::class);
        $this->app->singleton(\Cms\Core\Mcp\McpScopeRegistry::class, static function (): \Cms\Core\Mcp\McpScopeRegistry {
            $registry = new \Cms\Core\Mcp\McpScopeRegistry;
            $registry->register(new \Cms\Core\Mcp\CoreMcpScopes);

            return $registry;
        });
        // MCP server: one tool registry per application; Core's provider turns every registered resource into read tools.
        $this->app->singleton(\Cms\Core\Mcp\Tools\McpToolRegistry::class, static function ($app): \Cms\Core\Mcp\Tools\McpToolRegistry {
            $registry = new \Cms\Core\Mcp\Tools\McpToolRegistry;
            $registry->provider($app->make(\Cms\Core\Mcp\Tools\ResourceToolProvider::class));
            $registry->provider($app->make(\Cms\Core\Mcp\Tools\CoreToolProvider::class));

            return $registry;
        });
        // One importer per application, so every module's translation seeder in an install knows the rows created before it.
        $this->app->singleton(\Cms\Core\Services\TranslationModuleSeederImporter::class);
        $this->app->singleton(\Cms\Core\Services\Toolchain\ProcessRunner::class);
        $this->app->singleton(\Cms\Core\Services\SiteTemplates\TemplateImporterRegistry::class);
        $this->app->make(\Cms\Core\Services\SiteTemplates\TemplateImporterRegistry::class)->register(
            'core.menus',
            fn () => $this->app->make(\Cms\Core\Services\SiteTemplates\Importers\MenusImporter::class),
        );
        $this->app->singleton(\Cms\Core\Services\CoreUpgrade\CorePackageSource::class);
        $this->app->singleton(\Cms\Core\Services\CoreUpgrade\CoreHealthCheck::class);
        $this->app->singleton(\Cms\Core\Records\RecordRegistry::class);
        $this->app->singleton(\Cms\Core\SavedViews\SavedViewRegistry::class);
        $this->app->singleton(\Cms\Core\Services\StarterPacks\StarterContentRegistry::class);
        // Registered (not auto-resolved) so Education can guard its calls with app()->bound().
        $this->app->singleton(\Cms\Core\Services\UserTagService::class);
        $this->app->register(EventServiceProvider::class);
        // Every stored contact-form message may start a workflow (`trigger_event`, start only); set in register()
        // because the workflow trigger bootstrap reads the list once while Core boots.
        // `subject`: the trigger's own person for e-mail policy B (TriggerSubjectResolver): the sender saved on the inbox
        // message the event names, looked up by uuid on the server.
        config()->set('core.workflow_security.trigger_events.' . \App\Events\ContactMessageReceived::class, [
            'schema' => \App\Events\ContactMessageReceived::payloadSchema(),
            'subject' => ['kind' => 'contact_message', 'field' => 'message_uuid'],
        ]);
        \Cms\Core\Services\Ai\Usage\AiCallLog::trackQueueJobs($this->app['events']);
        // Routes are loaded before this provider boots and merges Core's config, so a route that exists only behind a
        // config flag must have its config merged here (skipped when the config is cached, which already holds it).
        foreach (['mcp', 'openapi'] as $flagged) {
            $this->mergeConfigFrom(module_path('Core', 'config/' . $flagged . '.php'), 'core.' . $flagged);
        }
        $this->app->register(RouteServiceProvider::class);
        $this->app->register(AuthServiceProvider::class);
        $this->app->register(CMSCacheServiceProvider::class);
        $this->app->register(CMSLoggerServiceProvider::class);
        //  Scoped (per request / per queue job): carries the R2-replication
        //  memo, which must not outlive one lifecycle or it could serve stale
        //  ledger answers inside long-running workers.
        $this->app->scoped(ImageVariantService::class);
        $this->app->scoped(\Cms\Core\Services\Forms\FormOptionSourceRegistry::class);
        $this->app->singleton(AgentToolRegistry::class, function ($app) {
            return new AgentToolRegistry($app, $app['config']);
        });
        $this->app->singleton(AgenticAiProviderInterface::class, function ($app) {
            $driver = strtolower(trim((string) $app['config']->get('core.agentic.ai_provider.driver', 'null')));

            return match ($driver) {
                'openai' => new OpenAiAgenticAiProvider($app->make(OpenAIClient::class)),
                // `agentic_ai` / `default` point back at this very binding, so they stay a Null provider here.
                '', 'null', 'agentic_ai', 'default' => new NullAgenticAiProvider(),
                // Any other provider the factory knows (anthropic/claude, gemini, deepseek, grok); unknown names
                // still end in a Null provider. The factory's own default-provider slot is never used for these.
                default => (new AgenticAiProviderFactory($app, new NullAgenticAiProvider()))->make($driver),
            };
        });
        $this->app->singleton(AgenticEmbeddingProviderInterface::class, function ($app) {
            $driver = (string) $app['config']->get('core.agentic.embedding_provider.driver', 'null');

            return match ($driver) {
                'openai' => new OpenAiAgenticEmbeddingProvider($app->make(OpenAIClient::class), $app->make(\Cms\Core\Services\Ai\Usage\AiGateway::class)),
                default => new NullAgenticEmbeddingProvider(),
            };
        });
        $this->app->singleton(ReasoningEngineInterface::class, function ($app) {
            $driver = strtolower(trim((string) $app['config']->get('core.agentic.ai_provider.driver', 'null')));
            $provider = $app->make(AgenticAiProviderInterface::class);

            if ($provider instanceof NullAgenticAiProvider) {
                return new NullReasoningEngine();
            }

            // Tool selection speaks the OpenAI tools / tool_calls dialect, so it stays on OpenAI whatever
            // AGENTIC_AI_PROVIDER_DRIVER is switched to (embeddings stay on OpenAI as well).
            return new OpenAiReasoningEngine(
                $driver === 'openai' ? $provider : new OpenAiAgenticAiProvider($app->make(OpenAIClient::class)),
                $app->make(AgentToolRegistry::class),
                new ToolDefinitionFormatter(),
                $app->make(AiTaskRuntime::class),
            );
        });
        $this->app->singleton(AgenticAiProviderFactory::class);
        $this->app->singleton(AgentRunner::class);
        $this->app->singleton(AgenticAuthorization::class);
        $this->app->singleton(AgentApprovalDiffBuilder::class);
        $this->app->singleton(AgentArtifactApplyService::class);
        $this->app->singleton(AgentApprovalService::class);
        $this->app->singleton(AgenticAdhocDispatchService::class);
        $this->app->singleton(AgentRunOperationsService::class);
        $this->app->singleton(AgentScheduleService::class);
        // Core sitemap (plan 2026-12-05): modules tag their sources; Core ships the manual / home page source.
        $this->app->singleton(\Cms\Core\Services\Sitemap\SitemapSources::class);
        $this->app->singleton(\Cms\Core\Services\Sitemap\SitemapChangeTracker::class);
        $this->app->tag([\Cms\Core\Services\Sitemap\ManualSitemapSource::class], \Cms\Core\Services\Sitemap\SitemapSources::TAG);
        // Recovery of lost work: modules tag their entries; `cms:recover` runs them.
        $this->app->singleton(\Cms\Core\Services\Recovery\RecoveryRegistry::class);
        $this->app->tag([
            \Cms\Core\Services\Execution\OutboxRecovery::class,
            \Cms\Core\Services\Ai\Usage\AiReservationRecovery::class,
            \Cms\Core\Services\Agentic\AgentScheduleRecovery::class,
        ], \Cms\Core\Services\Recovery\RecoveryRegistry::TAG);
        $this->app->tag([
            \Cms\Core\Services\Workflow\Triggers\WorkflowStartMessages::class, \Cms\Core\Services\Workflow\Triggers\WorkflowFailedMessages::class,
        ], \Cms\Core\Services\Execution\Outbox::HANDLERS);
        $this->app->singleton(AgenticPreflightChecker::class);
        $this->app->singleton(AgentToolProvisioner::class);
        // Scoped: one executor per request or queue job. The AgentToolRegistry it uses stays a singleton.
        $this->app->scoped(\Cms\Core\Services\Agentic\EphemeralAgentToolExecutor::class);
        $this->app->singleton(AiRuntimeConfigResolver::class);
        $this->app->singleton(\Cms\Core\Services\Ai\AiTaskRuntime::class, static fn ($app) => new \Cms\Core\Services\Ai\AiTaskRuntime(
            $app->make(AiRuntimeConfigResolver::class),
            $app->make(AgenticAiProviderFactory::class),
            $app->make(AgenticAiProviderInterface::class),
            $app->make(\Cms\Core\Services\Ai\Usage\AiGateway::class),
        ));
        $this->app->singleton(AiStructuredExtractionService::class, static fn ($app) => new AiStructuredExtractionService(
            $app->make(AgenticAiProviderInterface::class),
            $app->make(JsonSchemaShapeValidator::class),
            $app->make(AgenticAiProviderFactory::class),
            $app->make(AiRuntimeConfigResolver::class),
            $app->make(\Cms\Core\Services\Ai\Usage\AiGateway::class),
        ));
        $this->app->singleton(BulkRegistry::class);
        $this->app->singleton(\Cms\Core\Services\DataScope\DimensionRegistry::class, static fn ($app) => new \Cms\Core\Services\DataScope\DimensionRegistry(
            $app->make(\Nwidart\Modules\Contracts\RepositoryInterface::class)
        ));
        $this->app->scoped(\Cms\Core\Services\DataScope\ManifestScopeCatalog::class, static fn ($app) => new \Cms\Core\Services\DataScope\ManifestScopeCatalog(
            $app->make(\Nwidart\Modules\Contracts\RepositoryInterface::class)
        ));
        $this->app->scoped(\Cms\Core\Services\DataScope\ScopeResolver::class);
        $this->app->singleton(\Cms\Core\Services\DataScope\ScopedResourceRegistry::class);
        $this->app->scoped(\Cms\Core\Services\DataScope\DataScope::class);
        $this->app->singleton(\Cms\Core\Services\Webhooks\WebhookInbox::class);
        $this->app->singleton(\Cms\Core\Services\Import\ImportDefinitionRegistry::class);
        $this->app->singleton(\Cms\Core\Services\ConfigPackage\ConfigTableRegistry::class, static function () {
            $tables = new \Cms\Core\Services\ConfigPackage\ConfigTableRegistry();
            $tables->register('email_templates', ['key_name'], ['user_id'], ['language_id']);

            return $tables;
        });
        $this->app->singleton(\Cms\Core\Services\ConfigPackage\ConfigExportRegistry::class, static fn ($app) => new \Cms\Core\Services\ConfigPackage\ConfigExportRegistry(
            null,
            $app->make(\Cms\Core\Services\ConfigPackage\ConfigTableRegistry::class)
        ));
        $this->app->singleton(
            \Cms\Core\Services\Captcha\CaptchaServiceInterface::class,
            \Cms\Core\Services\Captcha\CaptchaGateway::class
        );

        $this->app->singleton('CacheHelper', function () {
            return new CacheHelper();
        });
    }

    protected function getModuleName(): string
    {
        return 'Core';
    }

    protected function getModuleNameLower(): string
    {
        return 'core';
    }

    /**
     * Boot the module and register its "needs attention" providers.
     *
     * @return void
     */
    public function boot(): void
    {
        // The agent answer envelope must wrap auth and throttle, which the framework priority list would otherwise
        // move ahead of it (their 401/429 would then miss the envelope and the request id).
        $httpKernel = $this->app->make(\Illuminate\Contracts\Http\Kernel::class);
        if (method_exists($httpKernel, 'prependToMiddlewarePriority')) {
            $httpKernel->prependToMiddlewarePriority(\Cms\Core\Http\Middleware\AgentAnswerEnvelope::class);
        }

        parent::boot();
        // `cms:theme-check` and the deploy preflight report a website template switch whose active.json does not
        // match the database (repaired by "Hoàn tất"); only Default runs website templates.
        \App\Support\Themes\ThemeCheck::extend('core.site-template-state', static function (string $host): array {
            if ($host !== \App\Support\Themes\SiteTheme::RUNTIME_HOST) {
                return [];
            }

            return app(\Cms\Core\Services\SiteTemplates\SiteTemplateSwitcher::class)->reconcile() === null
                ? []
                : [\Cms\Core\Services\SiteTemplates\SiteTemplateSwitcher::STATE_MISMATCH];
        });
        // `@moduleVite('<Module>', [...])` renders runtime-published or release assets.
        \Illuminate\Support\Facades\Blade::directive('moduleVite', static fn (string $expression): string => '<?php echo \\Cms\\Core\\Support\\ModuleAssets::tags(' . $expression . '); ?>');
        // API token audiences: Sanctum stores and loads tokens through the model with the audience and device columns.
        \Laravel\Sanctum\Sanctum::usePersonalAccessTokenModel(\Cms\Core\Models\ApiAccessToken::class);
        // A token issued for the MCP server is a credential of that endpoint only (it reads the token itself): the
        // Sanctum guard never signs anybody in with it, so every `auth:sanctum` route answers 401 in every token mode.
        \Laravel\Sanctum\Sanctum::authenticateAccessTokensUsing(
            static fn ($token, bool $isValid): bool => $isValid
                && $token->getAttribute('audience') !== \Cms\Core\Services\Security\TokenAudience::MCP
        );
        \Illuminate\Support\Facades\Route::aliasMiddleware('mcp.token', \Cms\Core\Http\Middleware\AuthenticateMcpToken::class);
        // Staff password rule (Settings > Sign-in security): requests that set or change a staff password use
        // `Password::defaults()`. The settings are read when a password is validated, never at boot. The callback is
        // process-wide and outlives this application (one test after another), so it answers only while the application
        // that registered it is current and not flushed; anywhere else the framework default applies.
        $app = $this->app;
        \Illuminate\Validation\Rules\Password::defaults(
            static fn (): \Illuminate\Validation\Rules\Password => \Illuminate\Container\Container::getInstance() === $app && $app->bound('config')
                ? $app->make(\Cms\Core\Services\Security\SignInSecuritySettings::class)->passwordRule()
                : \Illuminate\Validation\Rules\Password::min(8)
        );
        AgentApprovalAttentionProvider::register($this->app->make(AttentionRegistry::class));
        BackupAttentionProvider::register($this->app->make(AttentionRegistry::class));
        \Cms\Core\Services\Modules\Install\RevocationAttentionProvider::register($this->app->make(AttentionRegistry::class));
        \Cms\Core\Services\Modules\Install\EntitlementAttentionProvider::register($this->app->make(AttentionRegistry::class));
        \Cms\Core\Services\Dashboard\TokenAttentionProvider::register($this->app->make(AttentionRegistry::class));
        \Cms\Core\Services\Recovery\RecoveryAttentionProvider::register($this->app->make(AttentionRegistry::class));
        $this->registerTokenCleanupSchedule();
        $this->registerCoreUpgradeRunnerSchedule();
        $this->registerHubConnectPruneSchedule();
        $this->registerModuleInstallSchedule();
        $this->registerAdminRebuildRetrySchedule();
        $this->registerRecoverySchedule();
        $this->registerSitemap();
        $this->registerTokenRevocationTriggers();
        $this->registerDataScopeCleanup();
        $this->registerWebdavDisk();
        $this->registerGoogleDriveDisk();
        $this->registerOneDriveDisk();
        $this->registerHubSetupCodeAnnouncement();
        // Workflow trigger listeners (model events, allowlisted app events, run-in-progress tracking), once per boot.
        \Cms\Core\Services\Workflow\Triggers\WorkflowTriggerBootstrap::register($this->app->make('events'));
        // A schedule stops when someone other than its scheduler changes the project graph or turns the project on.
        foreach ([\Cms\Core\Models\Workflows\WorkflowStep::class, \Cms\Core\Models\Workflows\WorkflowConnection::class, \Cms\Core\Models\Workflows\WorkflowProject::class] as $workflowModel) {
            $workflowModel::observe(\Cms\Core\Observers\WorkflowScheduleOwnershipObserver::class);
        }
    }

    /**
     * first boot: after the first `migrate` of a site that has no hub credentials, print a one-time setup code
     * to the console when it is a terminal (once per site; `cms:hub-setup-code` issues a new one). Skipped in unit tests, outside the console
     * and while `cms:install` runs (it prints the code itself).
     *
     * @return void
     */
    protected function registerHubSetupCodeAnnouncement(): void
    {
        if (! $this->app->runningInConsole() || $this->app->runningUnitTests()) {
            return;
        }

        $this->app['events']->listen(\Illuminate\Database\Events\MigrationsEnded::class, static function (\Illuminate\Database\Events\MigrationsEnded $event): void {
            // `cms:install` prints the code itself at the end of its output.
            if ($event->method !== 'up' || app()->bound('cms.installing')) {
                return;
            }
            self::announceHubSetupCode(new \Symfony\Component\Console\Output\ConsoleOutput());
        });
    }

    /**
     * After `migrate`: print the first-boot setup code, but only to an interactive terminal. A deploy runs
     * migrate in CI, where the output lands in a stored log; there no code is issued and one line says how to get it.
     *
     * @param \Symfony\Component\Console\Output\OutputInterface $output
     * @return void
     */
    public static function announceHubSetupCode(\Symfony\Component\Console\Output\OutputInterface $output): void
    {
        $credentials = app(\Cms\Core\Services\Platform\HubCredentials::class);
        if (! \Cms\Core\Services\Platform\HubCredentials::consoleIsTerminal()) {
            if ($credentials->firstSetupCodeDue()) {
                $output->writeln('');
                $output->writeln('This site is not connected to the iSPA hub yet. Run php artisan cms:hub-setup-code in a terminal on the server to get the one-time setup code.');
            }

            return;
        }

        $code = $credentials->announceSetupCodeOnce();
        if ($code !== null) {
            $output->writeln('');
            $output->writeln('iSPA hub setup code (shown once, valid 7 days): ' . $code);
            $output->writeln('Enter it with the site id and secret on the "Connect iSPA Hub" screen. New code: php artisan cms:hub-setup-code');
        }
    }

    /**
     * API token security: prune expired Sanctum tokens daily and revoke unused ones daily (the command does nothing while the
     * cleanup setting is off). Entries are only registered here; they run when the scheduler runs.
     *
     * @return void
     */
    protected function registerTokenCleanupSchedule(): void
    {
        $this->app->afterResolving(\Illuminate\Console\Scheduling\Schedule::class, static function (\Illuminate\Console\Scheduling\Schedule $schedule): void {
            $schedule->command('sanctum:prune-expired --hours=24')->dailyAt('03:10')->name('sanctum:prune-expired')->withoutOverlapping()->onOneServer();
            $schedule->command('cms:tokens-revoke-unused --force')->dailyAt('03:20')->name('cms:tokens-revoke-unused')->withoutOverlapping()->onOneServer();
            // Recorded AI step inputs (workflow_step_inputs) are kept record_inputs_keep_days only.
            $schedule->command('cms:workflow-step-inputs-prune')->dailyAt('03:30')->name('cms:workflow-step-inputs-prune')->withoutOverlapping()->onOneServer();
        });
    }

    /**
     * Core sitemap (plan 2026-12-05-core-sitemap): mark groups for rebuild when watched models change, and rebuild
     * due groups every 15 minutes inside the scheduler process (no extra PHP process per site).
     *
     * @return void
     */
    protected function registerSitemap(): void
    {
        \Cms\Core\Services\Sitemap\SitemapChangeTracker::register($this->app->make('events'));
        $this->app->afterResolving(\Illuminate\Console\Scheduling\Schedule::class, static function (\Illuminate\Console\Scheduling\Schedule $schedule): void {
            $schedule->call(static fn () => app(\Cms\Core\Services\Sitemap\SitemapBuilder::class)->buildDue())
                ->everyFifteenMinutes()->name('core:sitemap-build')->withoutOverlapping(30)->onOneServer();
        });
    }

    /**
     * One-tap hub connect (review 2026-11-22): delete connect attempts that ended more than a day ago, daily.
     *
     * @return void
     */
    protected function registerHubConnectPruneSchedule(): void
    {
        $this->app->afterResolving(\Illuminate\Console\Scheduling\Schedule::class, static function (\Illuminate\Console\Scheduling\Schedule $schedule): void {
            $schedule->call(static fn () => app(\Cms\Core\Services\Platform\HubOneTapConnect::class)->prune())
                ->dailyAt('03:30')->name('core:hub-connect-attempts-prune')->withoutOverlapping()->onOneServer();
        });
    }

    /**
     * One-click core upgrade (spec 2026-11-22): the upgrade runner picks up an upgrade or restore asked from the admin.
     * Sites whose scheduler runs as the code owner need no extra cron line; others add `php ispa upgrade --run-requested`.
     * Only the cheap pre-boot check runs inside `schedule:run`; a waiting request starts the runner as its own detached
     * process ({@see \Cms\Core\Services\CoreUpgrade\CoreRunnerLauncher}), whose lock keeps one runner at a time.
     *
     * @return void
     */
    protected function registerCoreUpgradeRunnerSchedule(): void
    {
        $this->app->afterResolving(\Illuminate\Console\Scheduling\Schedule::class, static function (\Illuminate\Console\Scheduling\Schedule $schedule): void {
            $schedule->call(static fn () => app(\Cms\Core\Services\CoreUpgrade\CoreRunnerLauncher::class)->tick())
                ->name('core-upgrade-runner')->everyMinute();
        });
    }

    /**
     * a failed admin build heals by itself. Every five minutes the scheduler queues the rebuild the
     * Webmaster's button would queue, when the admin still needs one, with a growing wait after failed retries
     * ({@see \Cms\Core\Services\Modules\Install\AdminRebuildState::queueAutomaticRetry()}). Nothing else runs when
     * the admin is fine (a few small queries).
     *
     * @return void
     */
    protected function registerAdminRebuildRetrySchedule(): void
    {
        $this->app->afterResolving(\Illuminate\Console\Scheduling\Schedule::class, static function (\Illuminate\Console\Scheduling\Schedule $schedule): void {
            $schedule->call(static fn () => app(\Cms\Core\Services\Modules\Install\AdminRebuildState::class)->queueAutomaticRetry())
                ->everyFiveMinutes()->name('core:admin-rebuild-retry')->withoutOverlapping(60)->onOneServer();
        });
    }

    /**
     * Module install without a queue worker (spec 2026-11-22): a heartbeat every minute proves the scheduler runs
     * (the install preflight reads it); it is an in-process callback, so it starts no extra process. The
     * pending-install runner, which runs in its own background process, is registered only while the scheduler runs
     * installs ({@see \Cms\Core\Services\Modules\Install\InstallRunDispatcher::schedulerRunsInstalls()}: queue `sync`,
     * or a `retry_after` not longer than the install job timeout): with a safe real queue a worker runs installs, so the many sites on one server do not each start a PHP
     * process every minute. The runner's overlap lock outlives the longest allowed install run
     * ({@see \Cms\Core\Services\Modules\Install\InstallRunDispatcher::lockMinutes()}).
     *
     * @return void
     */
    protected function registerModuleInstallSchedule(): void
    {
        $this->app->afterResolving(\Illuminate\Console\Scheduling\Schedule::class, static function (\Illuminate\Console\Scheduling\Schedule $schedule): void {
            $schedule->call(static fn () => app(\Cms\Core\Services\Scheduler\SchedulerHeartbeat::class)->beat())
                ->everyMinute()->name('core:scheduler-heartbeat');
            // Upgrade-all (spec 2026-11-26): while a run is open, move it on every minute in a process of its own, on
            // every site (a queue site also gets a pushed job after each install; the runner's lock keeps one at a time).
            $schedule->command(\Cms\Core\Console\Commands\UpdateBatchAdvanceCommand::NAME)
                ->everyMinute()->name(\Cms\Core\Console\Commands\UpdateBatchAdvanceCommand::NAME)
                ->withoutOverlapping(\Cms\Core\Services\Modules\Install\InstallRunDispatcher::lockMinutes())->runInBackground()
                ->when(static function (): bool {
                    try {
                        return app(\Cms\Core\Services\UpdateBatch\UpdateBatches::class)->open() !== null;
                    } catch (\Throwable) {
                        return false;
                    }
                });
            // Website template runs: the stale sweep runs on every site; continuing a run happens here only where the
            // scheduler runs installs (the command checks the same rule), since a delaying queue continues runs itself.
            $schedule->command(\Cms\Core\Console\Commands\SiteTemplateResumeCommand::NAME)
                ->everyMinute()->name(\Cms\Core\Console\Commands\SiteTemplateResumeCommand::NAME)
                ->withoutOverlapping(\Cms\Core\Services\Modules\Install\InstallRunDispatcher::lockMinutes())->runInBackground()
                ->when(static fn (): bool => \Cms\Core\Console\Commands\SiteTemplateResumeCommand::hasWork());
            if (! \Cms\Core\Services\Modules\Install\InstallRunDispatcher::schedulerRunsInstalls()) {
                return;
            }
            $schedule->command(\Cms\Core\Console\Commands\ModuleInstallRunPendingCommand::NAME)
                ->everyMinute()->name(\Cms\Core\Console\Commands\ModuleInstallRunPendingCommand::NAME)
                ->withoutOverlapping(\Cms\Core\Services\Modules\Install\InstallRunDispatcher::lockMinutes())->runInBackground()
                ->when(static fn (): bool => \Cms\Core\Console\Commands\ModuleInstallRunPendingCommand::hasWork());
        });
    }

    /**
     * Recovery of accepted work whose job or worker was lost ({@see \Cms\Core\Contracts\Recovery\RecoveryEntry}). The
     * check runs inside `schedule:run`, so a minute without overdue work starts no process.
     *
     * @return void
     */
    protected function registerRecoverySchedule(): void
    {
        $this->app->afterResolving(\Illuminate\Console\Scheduling\Schedule::class, static function (\Illuminate\Console\Scheduling\Schedule $schedule): void {
            $schedule->command(\Cms\Core\Console\Commands\RecoverCommand::NAME)
                ->everyMinute()->name(\Cms\Core\Console\Commands\RecoverCommand::NAME)
                ->withoutOverlapping(10)->runInBackground()
                ->when(static fn (): bool => \Cms\Core\Console\Commands\RecoverCommand::hasWork());
            // An update of this site whose process died with the site still open. With the site closed `schedule:run` never
            // gets this far; the update gate starts the same command instead (App\Support\Updates\UpdateGate).
            $schedule->command(\Cms\Core\Console\Commands\UpdateRecoverCommand::NAME, ['--auto'])
                ->everyMinute()->name(\Cms\Core\Console\Commands\UpdateRecoverCommand::NAME)->runInBackground()
                ->when(static fn (): bool => \App\Support\Updates\UpdateRecord::read() !== null && ! \App\Support\Updates\UpdateLocks::runTaken());
            $schedule->call(static fn (): int => app(\Cms\Core\Services\Execution\Outbox::class)->prune() + app(\Cms\Core\Services\Execution\EffectLedger::class)->prune())
                ->dailyAt('03:40')->name('core:execution-records-prune')->withoutOverlapping()->onOneServer();
        });
    }

    /**
     * API token security: end API tokens when the account status, type or deletion state changes or a second factor is enabled.
     *
     * @return void
     */
    protected function registerTokenRevocationTriggers(): void
    {
        $events = $this->app['events'];
        $events->listen('eloquent.updated: ' . \App\Models\User::class, static function (\App\Models\User $user): void {
            app(\Cms\Core\Listeners\RevokeTokensOnAccountChange::class)->userUpdated($user);
        });
        $events->listen('eloquent.deleted: ' . \App\Models\User::class, static function (\App\Models\User $user): void {
            app(\Cms\Core\Listeners\RevokeTokensOnAccountChange::class)->userDeleted($user);
        });
        $events->listen('eloquent.saved: ' . \Cms\Core\Models\UserMfaFactor::class, static function (\Cms\Core\Models\UserMfaFactor $factor): void {
            app(\Cms\Core\Listeners\RevokeTokensOnAccountChange::class)->factorSaved($factor);
        });
    }

    /**
     * Register the 'webdav' Storage driver (Laravel has no built-in one) used by backup destinations. The Sabre client
     * is lazy, so building the disk makes no network request.
     *
     * @return void
     */
    protected function registerWebdavDisk(): void
    {
        \Illuminate\Support\Facades\Storage::extend('webdav', static function ($app, array $config) {
            $client = new \Sabre\DAV\Client([
                'baseUri' => (string) ($config['baseUri'] ?? ''),
                'userName' => (string) ($config['userName'] ?? ''),
                'password' => (string) ($config['password'] ?? ''),
            ]);
            $adapter = new \League\Flysystem\WebDAV\WebDAVAdapter($client, (string) ($config['pathPrefix'] ?? ''));

            return new \Illuminate\Filesystem\FilesystemAdapter(new \League\Flysystem\Filesystem($adapter, $config), $adapter, $config);
        });
    }

    /**
     * Register the 'gdrive' Storage driver used by Google Drive backup destinations. The adapter is lazy and gets its
     * access tokens from the OAuth connector, so building the disk makes no network request.
     *
     * @return void
     */
    protected function registerGoogleDriveDisk(): void
    {
        \Illuminate\Support\Facades\Storage::extend('gdrive', static function ($app, array $config) {
            $destination = \Cms\Core\Models\Backup\BackupDestination::query()
                ->where('uuid', (string) ($config['destination_uuid'] ?? ''))
                ->first();
            if ($destination === null) {
                throw new \InvalidArgumentException('BACKUP_DESTINATION_NOT_FOUND');
            }
            $adapter = new \Cms\Core\Services\Backup\Destinations\GoogleDriveAdapter(
                $destination,
                $app->make(\Cms\Core\Services\Backup\OAuth\OAuthConnector::class),
            );

            return new \Illuminate\Filesystem\FilesystemAdapter(new \League\Flysystem\Filesystem($adapter, $config), $adapter, $config);
        });
    }

    /**
     * Register the 'onedrive' Storage driver used by OneDrive backup destinations. The adapter is lazy and gets its
     * access tokens from the OAuth connector, so building the disk makes no network request.
     *
     * @return void
     */
    protected function registerOneDriveDisk(): void
    {
        \Illuminate\Support\Facades\Storage::extend('onedrive', static function ($app, array $config) {
            $destination = \Cms\Core\Models\Backup\BackupDestination::query()
                ->where('uuid', (string) ($config['destination_uuid'] ?? ''))
                ->first();
            if ($destination === null) {
                throw new \InvalidArgumentException('BACKUP_DESTINATION_NOT_FOUND');
            }
            $adapter = new \Cms\Core\Services\Backup\Destinations\OneDriveAdapter(
                $destination,
                $app->make(\Cms\Core\Services\Backup\OAuth\OAuthConnector::class),
            );

            return new \Illuminate\Filesystem\FilesystemAdapter(new \League\Flysystem\Filesystem($adapter, $config), $adapter, $config);
        });
    }

    /**
     * Delete data-scope assignments (and role grants) together with the user or role that owns them, so a reused
     * row id can never inherit a deleted subject's scope. Runs on soft and hard deletes (fail closed).
     *
     * @return void
     */
    protected function registerDataScopeCleanup(): void
    {
        \App\Models\User::deleted(static function (\App\Models\User $user): void {
            self::purgeDataScope(\Cms\Core\Models\DataScope\DataScopeAssignment::SUBJECT_USER, (int) $user->getKey(), false);
        });
        \Cms\Core\Models\Role::deleted(static function (\Cms\Core\Models\Role $role): void {
            self::purgeDataScope(\Cms\Core\Models\DataScope\DataScopeAssignment::SUBJECT_ROLE, (int) $role->getKey(), true);
        });
    }

    /**
     * Delete the assignments of one subject, plus role grants for roles; skipped when the tables do not exist.
     *
     * @param string $subjectType Assignment subject type.
     * @param int $subjectId Subject id.
     * @param bool $withGrants Also delete the role's grants.
     * @return void
     */
    protected static function purgeDataScope(string $subjectType, int $subjectId, bool $withGrants): void
    {
        // Cache only a positive answer, so a process that started before the migration picks the tables up later. Test suites
        // swap schemas inside one process (a later test class may not create the table), so there the question is asked each time.
        static $present = false;
        if (!$present || app()->runningUnitTests()) {
            $present = \Illuminate\Support\Facades\Schema::hasTable(\Cms\Core\Constants\CoreTableConstant::DATA_SCOPE_ASSIGNMENTS);
        }

        if (!$present) {
            return;
        }

        \Cms\Core\Models\DataScope\DataScopeAssignment::query()
            ->where('subject_type', $subjectType)
            ->where('subject_id', $subjectId)
            ->delete();

        if ($withGrants) {
            \Cms\Core\Models\DataScope\DataScopeGrant::query()->where('role_id', $subjectId)->delete();
        }
    }

    /**
     * Register commands in the format of Command::class
     *
     * @return void
     */
    protected function registerCommands(): void
    {
        $this->commands([
            GenerateLanguageFilePackCommand::class,
            ExportDatabaseTable::class,
            GenerateTemplateBladeCommand::class,
            ExportTranslatesToModuleSeederCommand::class,
            SyncModulePermissionsCommand::class,
            SyncModulesDatabaseCommand::class,
            SyncModuleTranslationsCommand::class,
            EncryptSettingsCommand::class,
            SetupCoreModuleCommand::class,
            ConvertSqlSeederToPhpCommand::class,
            SeedModulesCommand::class,
            SyncEmailTemplateCommand::class,
            SyncProvinceDataCommand::class,
            ScanTranslateUsageCommand::class,
            AdminI18nAuditCommand::class,
            AdminI18nRecoverCommand::class,
            GenerateImportTemplatesCommand::class,
            DeployPreflightCommand::class,
            WidgetCatalogAdoptCommand::class,
            WidgetHubAdoptCommand::class,
            WidgetCatalogVerifyCommand::class,
            WidgetRenderSnapshotCommand::class,
            StatusScanCommand::class,
            EnumUsageScanCommand::class,
            AgenticRunSchedulesCommand::class,
            \Cms\Core\Console\Commands\SitemapBuildCommand::class,
            AgenticPreflightCommand::class,
            AgentAnswerPreflightCommand::class,
            AgenticSyncToolsCommand::class,
            AgenticGrantProfileToolsCommand::class,
            AuditLegacyWidgetsCommand::class,
            AuditStorageReconciliationCommand::class,
            SyncUploadsToR2Command::class,
            DiscoverUploadStorageObjectsCommand::class,
            ApproveR2ContentChangeCommand::class,
            R2VerifyCommand::class,
            R2FailuresCommand::class,
            R2RetryCommand::class,
            R2BucketListingCommand::class,
            R2HealthCommand::class,
            R2EvictLocalCommand::class,
            ImageVariantWarmCommand::class,
            RetryWidgetArtifactPublicationCommand::class,
            GuardedModuleDisableCommand::class,
            \Cms\Core\Console\Commands\ModuleStatusCommand::class,
            MetaNormalizeCommand::class,
            AiCostSpikeCheckCommand::class,
            AiCallLogPruneCommand::class,
            \Cms\Core\Console\Commands\AiReservationsCommand::class,
            \Cms\Core\Console\Commands\TokensForgetCachedCommand::class,
            \Cms\Core\Console\Commands\AdminIpAllowListClearCommand::class,
            \Cms\Core\Console\Commands\TokensReportCommand::class,
            \Cms\Core\Console\Commands\TokensRevokeUnusedCommand::class,
            \Cms\Core\Console\Commands\TokensCutoverCommand::class,
            \Cms\Core\Console\Commands\AccountsRefreshLevelsCommand::class,
            \Cms\Core\Console\Commands\BackgroundTaskPruneCommand::class,
            \Cms\Core\Console\Commands\NotificationsPruneCommand::class,
            \Cms\Core\Console\Commands\WorkflowStepInputsPruneCommand::class,
            \Cms\Core\Console\Commands\ConfigPackageRunPruneCommand::class,
            \Cms\Core\Console\Commands\ConfigExportCommand::class,
            \Cms\Core\Console\Commands\ConfigImportCommand::class,
            \Cms\Core\Console\Commands\WorkflowPackageExportCommand::class,
            \Cms\Core\Console\Commands\WorkflowPackageCheckCommand::class,
            \Cms\Core\Console\Commands\WorkflowPackageInstallCommand::class,
            \Cms\Core\Console\Commands\InstallContactWorkflowCommand::class,
            \Cms\Core\Console\Commands\ManifestLintCommand::class,
            \Cms\Core\Console\Commands\UpgradePlanCommand::class,
            \Cms\Core\Console\Commands\MakeModuleCommand::class,
            \Cms\Core\Console\Commands\ModuleEditionReportCommand::class,
            \Cms\Core\Console\Commands\StarterPackLintCommand::class,
            \Cms\Core\Console\Commands\StarterPackExportCommand::class,
            \Cms\Core\Console\Commands\StarterPackApplyCommand::class,
            QueueWatchCommand::class,
            \Cms\Core\Console\Commands\WebhookReplayCommand::class,
            \Cms\Core\Console\Commands\WebhookPruneCommand::class,
            \Cms\Core\Console\Commands\BackupRunCommand::class,
            \Cms\Core\Console\Commands\BackupPruneCommand::class,
            \Cms\Core\Console\Commands\ModuleRevocationCheckCommand::class,
            \Cms\Core\Console\Commands\PlatformReportCommand::class,
            \Cms\Core\Console\Commands\OpenApiGenerateCommand::class,
            \Cms\Core\Console\Commands\ModuleIntegrityCommand::class,
            \Cms\Core\Console\Commands\HubSetupCodeCommand::class,
            \Cms\Core\Console\Commands\InstallCommand::class,
            \Cms\Core\Console\Commands\BackupScheduledCommand::class,
            \Cms\Core\Console\Commands\BackupVerifyCommand::class,
            \Cms\Core\Console\Commands\BackupRestoreTestCommand::class,
            \Cms\Core\Console\Commands\ModulePackageKeygenCommand::class,
            \Cms\Core\Console\Commands\ModulePackageSignCommand::class,
            \Cms\Core\Console\Commands\MakeSiteTemplateCommand::class,
            \Cms\Core\Console\Commands\SiteTemplateDevCommand::class,
            \Cms\Core\Console\Commands\SiteTemplateExportCommand::class,
            \Cms\Core\Console\Commands\SiteTemplateBuildCommand::class,
            \Cms\Core\Console\Commands\SiteTemplateScreenshotCommand::class,
            \Cms\Core\Console\Commands\WidgetBundleBuildCommand::class,
            \Cms\Core\Console\Commands\WidgetBundleSignCommand::class,
            \Cms\Core\Console\Commands\WidgetBundleMarkPublishedCommand::class,
            \Cms\Core\Console\Commands\WorkflowBundleBuildCommand::class,
            \Cms\Core\Console\Commands\WorkflowBundleSignCommand::class,
            \Cms\Core\Console\Commands\CorePackageBuildCommand::class,
            \Cms\Core\Console\Commands\CoreUpgradeCommand::class,
            \Cms\Core\Console\Commands\CoreUpgradeBackupCommand::class,
            \Cms\Core\Console\Commands\CoreUpgradeFinishCommand::class,
            \Cms\Core\Console\Commands\CoreHealthCheckCommand::class,
            \Cms\Core\Console\Commands\WorkflowRunCommand::class,
            \Cms\Core\Console\Commands\WorkflowRunScheduledCommand::class,
            \Cms\Core\Console\Commands\WorkflowIntegrityCheckCommand::class,
            \Cms\Core\Console\Commands\WorkflowResealCommand::class,
            \Cms\Core\Console\Commands\WorkflowPauseAllCommand::class,
            \Cms\Core\Console\Commands\EmergencyStopCommand::class,
            \Cms\Core\Console\Commands\WorkflowPreActionCommand::class,
            \Cms\Core\Console\Commands\AdminConfigCommand::class,
            \Cms\Core\Console\Commands\EnvSetCommand::class,
            \Cms\Core\Console\Commands\BuildCommand::class,
            \Cms\Core\Console\Commands\DevCommand::class,
            \Cms\Core\Console\Commands\ModulePackageBuildCommand::class,
            \Cms\Core\Console\Commands\ModulePackageAuditCommand::class,
            \Cms\Core\Console\Commands\ModuleInstallCommandRunCommand::class,
            \Cms\Core\Console\Commands\ModuleInstallRunPendingCommand::class,
            \Cms\Core\Console\Commands\SiteTemplateResumeCommand::class,
            \Cms\Core\Console\Commands\UpdateBatchAdvanceCommand::class,
            \Cms\Core\Console\Commands\RecoverCommand::class,
            \Cms\Core\Console\Commands\UpdateMigrateCommand::class,
            \Cms\Core\Console\Commands\UpdateRecoverCommand::class,
        ]);
    }

    /**
     * Register command Schedules.
     *
     * @return void
     */
    protected function registerCommandSchedules(): void
    {
        // Scheduling remains centralized in app/Console/Kernel to avoid duplicate cron registration.
    }
}
