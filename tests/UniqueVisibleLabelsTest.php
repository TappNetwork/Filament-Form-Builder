<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Tapp\FilamentFormBuilder\Models\FilamentForm;
use Tapp\FilamentFormBuilder\Models\FilamentFormField;
use Tapp\FilamentFormBuilder\Support\FieldLabel;
use Tapp\FilamentFormBuilder\Support\FieldLabelUniqueness;

beforeEach(function (): void {
    Schema::create('users', function (Blueprint $table): void {
        $table->id();
        $table->string('name');
        $table->string('email')->unique();
        $table->string('password');
        $table->timestamps();
    });

    foreach ([
        'create_dynamic_filament_form_tables',
        'add_schema_to_filament_form_fields',
        'change_label_to_text_in_filament_form_fields',
        'add_is_hidden_to_filament_form_fields',
    ] as $stub) {
        (require dirname(__DIR__)."/database/migrations/{$stub}.php.stub")->up();
    }

    $this->form = FilamentForm::query()->create(['name' => 'Survey']);
    $this->existing = field($this->form, 'My knowledge of wellness is:');
});

function field(FilamentForm $form, string $label, bool $hidden = false): FilamentFormField
{
    return $form->filamentFormFields()->create([
        'type' => 'TEXT', 'label' => $label, 'required' => false, 'is_hidden' => $hidden,
    ]);
}

function labelErrors(FilamentForm $form, string $label, ?FilamentFormField $editing = null): array
{
    return Validator::make(
        ['label' => $label],
        ['label' => [FieldLabelUniqueness::rule($form->getKey(), $editing)]],
    )->errors()->get('label');
}

it('rejects a new field whose label matches a visible field on the same form', function (): void {
    expect(labelErrors($this->form, 'My knowledge of wellness is:'))->toHaveCount(1);
});

it('says which field already uses the label', function (): void {
    $error = labelErrors($this->form, 'My knowledge of wellness is:')[0];

    expect($error)->toContain('already has this label')->toContain('hide');
});

it('treats whitespace, case, html and markdown differences as the same label', function (string $variant): void {
    expect(labelErrors($this->form, $variant))->toHaveCount(1);
})->with([
    'leading space' => ' My knowledge of wellness is:',
    'trailing space' => "My knowledge of wellness is:  \n",
    'inner spaces' => 'My   knowledge  of wellness is:',
    'tabs and newlines' => "My knowledge\tof\nwellness is:",
    'non-breaking space' => "My\u{00A0}knowledge of wellness is:",
    'case' => 'MY KNOWLEDGE OF WELLNESS IS:',
    'html paragraph' => '<p>My knowledge of <strong>wellness</strong> is:</p>',
    'html entities' => '<p>My&nbsp;knowledge of wellness is:</p>',
    'markdown bold' => '**My knowledge of wellness is:**',
    'markdown heading' => '## My knowledge of wellness is:',
    'markdown link' => 'My knowledge of [wellness](https://example.com) is:',
]);

it('reads the document the rich label editor submits', function (): void {
    $doc = ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [
        ['type' => 'text', 'marks' => [['type' => 'bold']], 'text' => 'My knowledge'],
        ['type' => 'text', 'text' => ' of wellness is:'],
    ]]]];

    $errors = Validator::make(['label' => $doc], ['label' => [FieldLabelUniqueness::rule($this->form->getKey())]])->errors()->get('label');

    expect($errors)->toHaveCount(1);
});

it('allows a label that differs in words', function (): void {
    expect(labelErrors($this->form, 'My knowledge of health is:'))->toBe([]);
});

it('allows the label of a hidden field to be reused', function (): void {
    $this->existing->update(['is_hidden' => true]);

    expect(labelErrors($this->form, 'My knowledge of wellness is:'))->toBe([]);
});

it('allows the same label on a different form', function (): void {
    $other = FilamentForm::query()->create(['name' => 'Other survey']);

    expect(labelErrors($other, 'My knowledge of wellness is:'))->toBe([]);
});

it('does not flag a field against itself when it is edited', function (): void {
    expect(labelErrors($this->form, 'My knowledge of wellness is:', $this->existing))->toBe([]);
});

it('rejects an edit that renames a field to another visible label', function (): void {
    $second = field($this->form, 'Second question');

    expect(labelErrors($this->form, ' my knowledge of WELLNESS is: ', $second))->toHaveCount(1);
});

it('does not check a hidden field that is being edited', function (): void {
    $retired = field($this->form, 'Retired question', hidden: true);
    $this->existing->update(['label' => 'Retired question']);

    expect(labelErrors($this->form, 'Retired question', $retired))->toBe([]);
});

it('blocks showing a hidden field that duplicates a visible one', function (): void {
    $hidden = field($this->form, ' my knowledge of wellness is:', hidden: true);

    expect(FieldLabelUniqueness::blockedFromShowing(collect([$hidden])))->toHaveCount(1);
});

it('allows showing a hidden field with a unique label', function (): void {
    $hidden = field($this->form, 'Retired question', hidden: true);

    expect(FieldLabelUniqueness::blockedFromShowing(collect([$hidden])))->toHaveCount(0);
});

it('blocks showing two hidden fields that duplicate each other', function (): void {
    $a = field($this->form, 'Retired question', hidden: true);
    $b = field($this->form, 'retired question', hidden: true);

    expect(FieldLabelUniqueness::blockedFromShowing(collect([$a, $b])))->toHaveCount(2);
});

it('lets a bulk show through when none of the selected fields clash', function (): void {
    $a = field($this->form, 'Retired one', hidden: true);
    $b = field($this->form, 'Retired two', hidden: true);

    expect(FieldLabelUniqueness::blockedFromShowing(collect([$a, $b])))->toHaveCount(0);
});

it('ignores selected fields that are already visible when showing', function (): void {
    expect(FieldLabelUniqueness::blockedFromShowing(collect([$this->existing])))->toHaveCount(0);
});

it('checks each form on its own when showing fields from several forms', function (): void {
    $other = FilamentForm::query()->create(['name' => 'Other survey']);
    $a = field($this->form, 'Same label', hidden: true);
    $b = field($other, 'Same label', hidden: true);

    expect(FieldLabelUniqueness::blockedFromShowing(collect([$a, $b])))->toHaveCount(0);
});

it('builds a comparison key that ignores formatting', function (): void {
    expect(FieldLabel::comparisonKey("<p> A  <em>Mixed</em>\nLabel </p>"))->toBe('a mixed label')
        ->and(FieldLabel::comparisonKey('snake_case_word stays'))->toBe('snake_case_word stays');
});
