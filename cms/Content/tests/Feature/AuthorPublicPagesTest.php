<?php

declare(strict_types=1);

use App\Models\User;
use Cms\Content\Models\Author;
use Cms\Content\Models\Post;
use Cms\Content\Services\Authors\PostAuthorService;
use Cms\Core\Models\Language;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

// Public byline `<x-content::author-byline>` and the author pages `/tac-gia/{slug}` and `/author/{slug}` (plan
// 2026-11-09-communication-authors-ratings 4.2 consent rule and 4.5). Run with VITE_TEMPLATE_FOLDER=Communication
// for the real project layout; the module view extends whichever project layout is active.

uses(TestCase::class, RefreshDatabase::class)->beforeEach(function (): void {
    $this->withoutVite();
    $this->withoutMiddleware([\App\Http\Middleware\HttpsProtocol::class]);
    config(['ispa-cms.folder_name' => 'Communication']);
    Cache::flush();
    foreach ([['Tiếng Việt', 'vi'], ['English', 'en']] as [$name, $path]) {
        Language::withoutEvents(static fn () => Language::query()->create(['name' => $name, 'path' => $path, 'code' => $path, 'status' => 'published', 'for_web' => true]));
    }
    DB::table('enumerates')->updateOrInsert(['enum_key' => 'status_published'], ['name' => 'Published', 'type' => 'status', 'created_at' => now(), 'updated_at' => now()]);
    DB::table('enumerates')->updateOrInsert(['enum_key' => 'status_draft'], ['name' => 'Draft', 'type' => 'status', 'created_at' => now(), 'updated_at' => now()]);
});

function publicAuthor(string $name, array $attributes = []): Author
{
    return Author::query()->forceCreate([
        'project_key' => 'Communication', 'name' => $name, 'slug' => (string) str($name)->slug(), 'status' => 'active', ...$attributes,
    ]);
}

function publicPost(string $name, string $status = 'status_published'): Post
{
    return Post::withoutEvents(static fn () => Post::query()->forceCreate([
        'uuid' => (string) str()->uuid(), 'name' => $name, 'type' => 'post', 'status' => $status, 'language_id' => 1,
        'published_at' => now()->subDay(),
    ]));
}

/** The author page needs a project layout; the local .env may name a project without one (run with VITE_TEMPLATE_FOLDER=Communication). */
function requireProjectLayout(): void
{
    if (!view()->exists(config('ispa-cms.folder') . 'layout.index')) {
        test()->markTestSkipped('The active project has no layout.index; run with VITE_TEMPLATE_FOLDER=Communication.');
    }
}

function credit(Post $post, array $rows): void
{
    app(PostAuthorService::class)->sync($post, $rows);
}

it('prints authors and translators with links and a student without consent as plain "Student"', function (): void {
    app()->setLocale('vi');
    $writer = publicAuthor('Phero Minh');
    $student = publicAuthor('Maria Lan', ['user_id' => User::forceCreate(['name' => 'Lan', 'email' => 'lan@s.local', 'password' => 'x', 'type' => 1])->id]);
    $translator = publicAuthor('Giuse Hoa');
    $hidden = publicAuthor('An Hidden', ['status' => 'hidden']);
    $post = publicPost('Bai');
    credit($post, [
        ['author_uuid' => $writer->uuid, 'role' => 'author'], ['author_uuid' => $student->uuid, 'role' => 'author'],
        ['author_uuid' => $hidden->uuid, 'role' => 'author'], ['author_uuid' => $translator->uuid, 'role' => 'translator'],
    ]);

    $html = Blade::render('<x-content::author-byline :post="$post" />', ['post' => $post->fresh()]);

    expect($html)->toContain('href="' . route('content.author.vi', ['slug' => 'phero-minh']) . '"')
        ->toContain('Phero Minh')->toContain('Giuse Hoa')
        ->toContain(__('content::text.authors.public.student'))
        ->not->toContain('Maria Lan')->not->toContain('maria-lan')->not->toContain('An Hidden');

    $student->forceFill(['public_consent_at' => now()])->save();
    $html = Blade::render('<x-content::author-byline :post="$post" />', ['post' => $post->fresh()]);
    expect($html)->toContain('Maria Lan')->toContain(route('content.author.vi', ['slug' => 'maria-lan']));

    expect(Blade::render('<x-content::author-byline :post="$post" />', ['post' => publicPost('None')]))->not->toContain('data-content-author-byline');
});

it('renders the author page in the project layout with written and translated posts, canonical and no noindex', function (): void {
    requireProjectLayout();
    $author = publicAuthor('Phero Minh', ['bio' => 'Giáo sư thần học']);
    $written = publicPost('Bai viet cong khai');
    $translated = publicPost('Bai dich cong khai');
    $draft = publicPost('Ban nhap', 'status_draft');
    credit($written, [['author_uuid' => $author->uuid, 'role' => 'author']]);
    credit($translated, [['author_uuid' => $author->uuid, 'role' => 'translator']]);
    credit($draft, [['author_uuid' => $author->uuid, 'role' => 'author']]);

    $html = (string) $this->get('/tac-gia/phero-minh')->assertOk()->getContent();

    expect($html)->toContain('data-content-author-page')->toContain('Phero Minh')->toContain('Giáo sư thần học')
        ->toContain('Bai viet cong khai')->toContain('Bai dich cong khai')->not->toContain('Ban nhap')
        ->toContain('<link rel="canonical" href="' . route('content.author.vi', ['slug' => 'phero-minh']) . '"')
        ->not->toContain('noindex');
    if (config('ispa-cms.folder') === 'communication::') {
        expect($html)->toContain('class="skip-link"'); // the Communication layout, not a bare page
    }
    $this->get('/author/phero-minh')->assertOk();
});

it('marks an author page without posts noindex', function (): void {
    requireProjectLayout();
    publicAuthor('Empty Author');

    expect((string) $this->get('/tac-gia/empty-author')->assertOk()->getContent())->toContain('<meta name="robots" content="noindex, follow" />');
});

it('answers 404 for a student without consent, a hidden, deleted or foreign author, and a disabled URL language', function (): void {
    requireProjectLayout();
    $user = User::forceCreate(['name' => 'Lan', 'email' => 'lan@s.local', 'password' => 'x', 'type' => 1]);
    $student = publicAuthor('Maria Lan', ['user_id' => $user->id]);
    publicAuthor('Hidden One', ['status' => 'hidden']);
    publicAuthor('Gone One')->delete();
    Author::query()->forceCreate(['project_key' => 'OtherSite', 'name' => 'Foreign', 'slug' => 'foreign', 'status' => 'active']);

    foreach (['maria-lan', 'hidden-one', 'gone-one', 'foreign', 'nobody'] as $slug) {
        $this->get('/tac-gia/' . $slug)->assertNotFound();
    }

    $student->forceFill(['public_consent_at' => now()])->save();
    $this->get('/tac-gia/maria-lan')->assertOk();

    Language::query()->where('path', 'en')->update(['for_web' => false]);
    Cache::flush();
    $this->get('/author/maria-lan')->assertNotFound();
});
