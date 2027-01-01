<?php

/**
 * The wording of the texts that iSPA Element asks for since 2026.12.25 (and of two older ones that were missing), imported from the real Core sidecar.
 */

uses(\Cms\Core\Tests\TestCase::class);

use Cms\Core\Services\TranslationModuleSeederImporter;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

const NEW_ELEMENT_TEXTS = [
    'text.element.datepicker.choose' => ['en' => 'Choose it in the calendar', 'vi' => 'Hãy chọn trong lịch'],
    'text.element.datepicker.invalid' => ['en' => 'Use the format {format}', 'vi' => 'Nhập theo định dạng {format}'],
    'text.element.form.unfinished' => ['en' => 'Finish typing in this field first', 'vi' => 'Vui lòng nhập xong ô này trước'],
    'text.element.rangepicker.incomplete' => ['en' => 'Enter both dates', 'vi' => 'Nhập đủ ngày bắt đầu và ngày kết thúc'],
    'text.element.timepicker.incomplete' => ['en' => 'Enter both times', 'vi' => 'Nhập đủ giờ bắt đầu và giờ kết thúc'],
    'text.element.timepicker.invalid' => ['en' => 'Use the format {format}', 'vi' => 'Nhập theo định dạng {format}'],
    'text.element.toast.label' => ['en' => 'Messages', 'vi' => 'Thông báo'],
    'text.element.upload.rejected_replaced' => [
        'en' => '{name}: not added, because the list of files changed. Choose it again',
        'vi' => '{name}: chưa thêm được vì danh sách tệp vừa thay đổi. Vui lòng chọn lại tệp',
    ],
];

beforeEach(function () {
    Schema::dropIfExists('translates');
    Schema::create('translates', function (Blueprint $table) {
        $table->id();
        $table->text('modules')->nullable();
        $table->string('group_name')->nullable();
        $table->string('name')->unique();
        $table->json('text')->nullable();
        $table->boolean('for_web')->default(false);
        $table->boolean('for_adm')->default(false);
        $table->boolean('for_app')->default(false);
        $table->string('status')->nullable();
        $table->timestamps();
        $table->softDeletes();
    });

    $this->authored = array_values(array_filter(
        require base_path('cms/Core/database/seeders/sql/translate-admin-authored.php'),
        fn (array $row): bool => array_key_exists($row['name'], NEW_ELEMENT_TEXTS)
    ));
    $this->import = fn (array $exported = [], ?array $authored = null): array => (new TranslationModuleSeederImporter())
        ->importRecords('Core', $exported, 'dummy', $authored ?? $this->authored);
    $this->rows = fn (): array => DB::table('translates')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
    $this->text = fn (string $name): array => json_decode((string) DB::table('translates')->where('name', $name)->value('text'), true);
});

afterEach(fn () => Schema::dropIfExists('translates'));

test('the new texts arrive in both languages, and a second import writes nothing', function () {
    $first = ($this->import)();

    expect($first['created'])->toBe(8);
    foreach (NEW_ELEMENT_TEXTS as $name => $text) {
        expect(($this->text)($name))->toEqual($text);
    }

    $before = ($this->rows)();
    $this->travel(1)->days();
    $second = ($this->import)();

    expect([$second['created'], $second['linked'], $second['updated']])->toBe([0, 0, 0])
        ->and(($this->rows)())->toBe($before);
});

test('the import leaves the other texts of a site and a language it added alone', function () {
    DB::table('translates')->insert([
        ['name' => 'text.element.toast.dismiss', 'group_name' => 'text', 'modules' => '["Core"]', 'text' => '{"en":"Hide","vi":"Ẩn đi"}'],
        ['name' => 'text.element.toast.label', 'group_name' => 'text', 'modules' => '["Core"]', 'text' => '{"en":"Messages","vi":"Thông báo","fr":"Avis"}'],
    ]);

    expect(($this->import)()['created'])->toBe(7)
        ->and(($this->text)('text.element.toast.dismiss'))->toEqual(['en' => 'Hide', 'vi' => 'Ẩn đi'])
        ->and(($this->text)('text.element.toast.label'))->toEqual(['en' => 'Messages', 'vi' => 'Thông báo', 'fr' => 'Avis']);
});

test('a site that reworded one of them keeps its words from exported rows, but not from the authored ones', function () {
    ($this->import)();
    DB::table('translates')->where('name', 'text.element.toast.label')->update(['text' => '{"en":"Notices","vi":"Tin báo"}']);

    ($this->import)($this->authored, []);
    expect(($this->text)('text.element.toast.label'))->toEqual(['en' => 'Notices', 'vi' => 'Tin báo']);

    // decision of 2026-10-14 for every authored text of the CMS: the source wins.
    expect(($this->import)()['updated'])->toBe(1)
        ->and(($this->text)('text.element.toast.label'))->toEqual(NEW_ELEMENT_TEXTS['text.element.toast.label']);
});
