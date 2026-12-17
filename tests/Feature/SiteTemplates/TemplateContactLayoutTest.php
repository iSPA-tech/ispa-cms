<?php

declare(strict_types=1);

use Cms\Content\Support\PageLayoutView;
use Cms\Core\Interfaces\FieldInterface;
use Cms\Core\Models\Field;
use Cms\Core\Models\FieldItem;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\View;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/*
 * The contact page style a website template ships (`theme/views/page-layouts/contact.blade.php`): a page whose
 * `config.page_layout` is `contact` renders its blocks and then the site contact form; with no contact form on the site
 * nothing renders in its place and the page still works.
 */

const TCL_SOURCE = 'site-templates/WeddingEvent/theme/views';

beforeEach(function () {
    // Template sources are not in every tree (the public release ships none).
    if (! is_dir(base_path(TCL_SOURCE . '/page-layouts'))) {
        $this->markTestSkipped('No WeddingEvent template source in this tree.');
    }
    $this->tmp = sys_get_temp_dir() . '/tcl-' . bin2hex(random_bytes(6));
    // The template views under a namespace of their own, with a bare layout, so only the page style is under test.
    (new Filesystem())->copyDirectory(base_path(TCL_SOURCE . '/page-layouts'), $this->tmp . '/page-layouts');
    mkdir($this->tmp . '/layout', 0755, true);
    file_put_contents($this->tmp . '/layout/index.blade.php', "<main>@yield('content')</main>@stack('end-script')@stack('script')");
    View::addNamespace('tcltemplate', $this->tmp);
    config(['ispa-cms.folder' => 'tcltemplate::']);
});

afterEach(function () {
    if (isset($this->tmp)) {
        (new Filesystem())->deleteDirectory($this->tmp);
    }
});

function tclPage(): object
{
    return (object) [
        'type' => 'page',
        'name' => 'Liên hệ',
        'description' => '',
        'config' => ['page_layout' => 'contact'],
        'content' => [['type' => 'text', 'value' => '<p>Hãy gọi cho chúng tôi.</p>']],
    ];
}

/** A contact form with one text field, as the admin form builder stores it. */
function tclContactForm(): Field
{
    $form = new Field(['name' => 'Liên hệ', 'form_id' => 'contact', 'custom' => [], 'styles' => null, 'status' => 1]);
    $form->id = 7;
    $item = new FieldItem(['field_name' => 'full_name', 'type' => 'text', 'custom' => ['required' => true], 'name_trans_key' => 'Họ tên', 'phd_trans_key' => 'Họ tên']);
    $form->setRelation('items', collect([$item]));

    return $form;
}

function tclFields(?Field $form): void
{
    $fields = Mockery::mock(FieldInterface::class);
    $fields->shouldReceive('findBy')->andReturn($form);
    app()->instance(FieldInterface::class, $fields);
    cache()->forget(make_key(['type' => 'form', 'form_id' => 'contact']));
}

it('renders the page blocks and then the site contact form for a page with the contact page style', function () {
    tclFields(tclContactForm());
    $page = tclPage();

    $view = PageLayoutView::resolve($page);
    expect($view)->toBe('tcltemplate::page-layouts.contact');

    $html = view($view, ['view' => $page])->render();
    expect($html)->toContain('Hãy gọi cho chúng tôi.')
        ->toContain('data-page-layout="contact"')
        ->toContain('<form id="formContact"')
        ->toContain('name="full_name"')
        ->toContain('js/alpine.min.js')
        ->toContain('js/validator.min.js')
        ->toContain('function formContact()');
});

it('renders the page without a form when the site has no contact form', function () {
    tclFields(null);
    $page = tclPage();

    $html = view(PageLayoutView::resolve($page), ['view' => $page])->render();
    expect($html)->toContain('Hãy gọi cho chúng tôi.')
        ->not->toContain('<form');
});
