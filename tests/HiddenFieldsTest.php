<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Tapp\FilamentFormBuilder\Exports\FilamentFormUsersExport;
use Tapp\FilamentFormBuilder\Livewire\FilamentForm\Show;
use Tapp\FilamentFormBuilder\Models\FilamentForm;
use Tapp\FilamentFormBuilder\Models\FilamentFormField;
use Tapp\FilamentFormBuilder\Models\FilamentFormUser;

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
});

function surveyWithDuplicatedQuestion(): array
{
    $form = FilamentForm::query()->create(['name' => 'Survey', 'permit_guest_entries' => true]);

    $old = $form->filamentFormFields()->create([
        'type' => 'TEXT', 'label' => 'Old optional question', 'required' => false, 'order' => 1,
    ]);
    $new = $form->filamentFormFields()->create([
        'type' => 'TEXT', 'label' => 'New required question', 'required' => true, 'order' => 2,
    ]);

    return [$form, $old, $new];
}

it('defaults fields to visible', function (): void {
    [, $old] = surveyWithDuplicatedQuestion();

    expect($old->fresh()->is_hidden)->toBeFalse();
});

it('leaves hidden fields out of the participant form, even when they are required', function (): void {
    [$form, $old, $new] = surveyWithDuplicatedQuestion();
    $old->update(['required' => true, 'is_hidden' => true]);

    $show = new Show;
    $show->filamentForm = $form->fresh()->load('filamentFormFields');

    $schema = $show->getFormSchema();

    expect($schema)->toHaveCount(1)
        ->and($schema[0]->getName())->toBe((string) $new->id);
});

it('keeps answers to now-hidden fields in entry views and exports', function (): void {
    [$form, $old, $new] = surveyWithDuplicatedQuestion();

    $entry = FilamentFormUser::query()->create([
        'filament_form_id' => $form->id,
        'entry' => [
            ['type' => 'Text', 'field' => 'Old optional question', 'answer' => 'Old answer', 'field_id' => $old->id],
            ['type' => 'Text', 'field' => 'New required question', 'answer' => 'New answer', 'field_id' => $new->id],
        ],
    ]);

    $old->update(['is_hidden' => true]);

    $export = new FilamentFormUsersExport(FilamentFormUser::query()->get());

    expect($entry->fresh()->key_value_entry)->toBe([
        'Old optional question' => 'Old answer',
        'New required question' => 'New answer',
    ])
        ->and($export->headings())->toBe(['name', 'created_at', 'updated_at', 'Old optional question', 'New required question'])
        ->and($export->map($entry->fresh()))->toContain('Old answer', 'New answer');
});

it('can be hidden and shown again without touching the field', function (): void {
    [, $old] = surveyWithDuplicatedQuestion();

    $old->update(['is_hidden' => true]);
    expect(FilamentFormField::query()->visible()->count())->toBe(1);

    $old->update(['is_hidden' => false]);
    expect(FilamentFormField::query()->visible()->count())->toBe(2);
});
