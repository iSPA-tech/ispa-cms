<?php

namespace Tests\Feature;

use App\Http\Middleware\HttpsProtocol;
use App\Support\LocaleManager;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * on a website with several languages, a first visit with no choice of its own (no URL
 * language, no picked language in the session or cookie) opens in the visitor's browser language when the site has
 * it, and in the site default otherwise. A choice the visitor made still wins; a single-language site keeps its one
 * language.
 */
class BrowserLanguageFirstVisitTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('ispa-cms.available_languages', ['en', 'en-US', 'vi', 'vi-VN']);
        config()->set('ispa-cms.project_default_locale', 'vi');
    }

    public function test_an_english_browser_opens_a_vietnamese_default_bilingual_site_in_english(): void
    {
        $this->languages(['vi', 'en'], default: 'vi');

        $this->assertSame('en', LocaleManager::determineForWeb($this->visit('en-US,en;q=0.9')));
    }

    public function test_no_browser_language_opens_the_site_default(): void
    {
        $this->languages(['vi', 'en'], default: 'vi');

        $this->assertSame('vi', LocaleManager::determineForWeb($this->visit(null)));
    }

    public function test_a_browser_language_the_site_does_not_have_opens_the_site_default(): void
    {
        $this->languages(['vi', 'en'], default: 'vi');

        $this->assertSame('vi', LocaleManager::determineForWeb($this->visit('fr-FR,fr;q=0.9')));
    }

    public function test_the_best_browser_language_the_site_has_wins(): void
    {
        $this->languages(['vi', 'en'], default: 'vi');

        $this->assertSame('en', LocaleManager::determineForWeb($this->visit('fr-FR,fr;q=0.9,en;q=0.8,vi;q=0.7')));
        $this->assertSame('en', LocaleManager::determineForWeb($this->visit('vi;q=0.4, en;q=0.9')));
        $this->assertSame('vi', LocaleManager::determineForWeb($this->visit('en;q=0, vi-VN')));
    }

    public function test_a_language_the_visitor_picked_wins_over_the_browser(): void
    {
        $this->languages(['vi', 'en'], default: 'vi');

        $request = $this->visit('en-US,en;q=0.9');
        LocaleManager::rememberChoice($request, 'vi');
        $this->assertSame('vi', LocaleManager::determineForWeb($request));

        $cookie = $this->visit('en-US,en;q=0.9', cookies: ['locale' => 'vi']);
        $this->assertSame('vi', LocaleManager::determineForWeb($cookie));
    }

    public function test_a_language_stored_without_a_choice_no_longer_sticks(): void
    {
        $this->languages(['vi', 'en'], default: 'vi');

        // Older releases stored every resolved language in the session, the site default included.
        $request = $this->visit('en-US,en;q=0.9');
        $request->session()->put('locale', 'vi');

        $this->assertSame('en', LocaleManager::determineForWeb($request));
    }

    public function test_a_single_language_site_keeps_its_language(): void
    {
        $this->languages(['vi'], default: 'vi');

        $this->assertSame('vi', LocaleManager::determineForWeb($this->visit('en-US,en;q=0.9')));
    }

    public function test_pages_that_follow_the_browser_say_so_in_vary_and_keep_no_session_language(): void
    {
        $this->languages(['vi', 'en'], default: 'vi');
        $this->withoutMiddleware(HttpsProtocol::class);
        Route::middleware('web')->get('/_browser-language-probe', fn () => app()->getLocale() . '|' . get_lang_id());

        $response = $this->get('/_browser-language-probe', ['Accept-Language' => 'en-US,en;q=0.9']);
        $response->assertSeeText('en|2');
        $this->get('/_browser-language-probe', ['Accept-Language' => ''])->assertSeeText('vi|1');
        $this->assertStringContainsString('Accept-Language', (string) $response->headers->get('Vary'));
        $response->assertSessionMissing('locale');

        $picked = $this->withSession(['locale' => 'vi', LocaleManager::SESSION_CHOICE => true])
            ->get('/_browser-language-probe', ['Accept-Language' => 'en-US,en;q=0.9']);
        $picked->assertSeeText('vi|1');
        $this->assertStringNotContainsString('Accept-Language', (string) $picked->headers->get('Vary'));
    }

    public function test_picking_a_language_is_remembered_as_a_choice(): void
    {
        $this->languages(['vi', 'en'], default: 'vi');
        $this->withoutMiddleware(HttpsProtocol::class);

        $this->get('/lang/vi', ['Accept-Language' => 'en-US,en;q=0.9'])
            ->assertSessionHas('locale', 'vi')
            ->assertSessionHas(LocaleManager::SESSION_CHOICE, true);
    }

    private function visit(?string $acceptLanguage, array $cookies = []): Request
    {
        $server = $acceptLanguage === null ? [] : ['HTTP_ACCEPT_LANGUAGE' => $acceptLanguage];
        $request = Request::create('/login', 'GET', [], $cookies, [], $server);
        if ($acceptLanguage === null) {
            // Request::create() adds an English Accept-Language of its own; a crawler or a bare client sends none.
            $request->headers->remove('Accept-Language');
        }
        $request->setLaravelSession($this->app['session.store']);

        return $request;
    }

    /**
     * @param  list<string>  $forWeb
     */
    private function languages(array $forWeb, string $default): void
    {
        Cache::flush();
        Schema::dropIfExists('languages');
        Schema::create('languages', static function (Blueprint $table): void {
            $table->increments('id');
            $table->string('name');
            $table->string('path');
            $table->string('path_alias')->nullable();
            $table->string('flag')->nullable();
            $table->string('currency')->nullable();
            $table->boolean('default_web')->default(false);
            $table->boolean('for_web')->default(true);
            $table->softDeletes();
        });
        foreach (['vi' => 'Vietnamese', 'en' => 'English'] as $path => $name) {
            DB::table('languages')->insert([
                'name' => $name, 'path' => $path, 'default_web' => $path === $default, 'for_web' => in_array($path, $forWeb, true),
            ]);
        }
    }
}
