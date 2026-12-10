<?php

namespace Tapp\FilamentFormBuilder\Livewire\FilamentForm;

use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Forms\Components\Field;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\URL;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\Features\SupportFileUploads\WithFileUploads;
use Tapp\FilamentFormBuilder\Enums\FilamentFieldTypeEnum;
use Tapp\FilamentFormBuilder\Events\EntrySaved;
use Tapp\FilamentFormBuilder\Models\FilamentForm;
use Tapp\FilamentFormBuilder\Models\FilamentFormField;
use Tapp\FilamentFormBuilder\Models\FilamentFormUser;
use Tapp\FilamentFormBuilder\Support\FieldLabel;

/**
 * @property Schema $form
 */
class Show extends Component implements HasActions, HasForms
{
    use InteractsWithActions;
    use InteractsWithForms;
    use WithFileUploads;

    public FilamentForm $filamentForm;

    public bool $blockRedirect;

    public bool $preview;

    public bool $allowMultipleSubmissions = false;

    public ?array $data = [];

    public function mount(FilamentForm $form, bool $blockRedirect = false, bool $preview = false, bool $allowMultipleSubmissions = false): void
    {
        $this->preview = $preview;

        $this->filamentForm = $form->load('filamentFormFields');

        $this->form->fill($this->data);

        $this->blockRedirect = $blockRedirect;
        $this->allowMultipleSubmissions = $allowMultipleSubmissions;
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components($this->getFormSchema())
            ->statePath('data');
    }

    public function getFormSchema(): array
    {
        $schema = [];

        /** @var FilamentFormField $fieldData */
        foreach ($this->filamentForm->filamentFormFields->where('is_hidden', false) as $fieldData) {
            $filamentField = $fieldData->type->className()::make($fieldData->id);

            $filamentField = $this->parseField($filamentField, $fieldData->toArray());

            if ($fieldData->type === FilamentFieldTypeEnum::SELECT_MULTIPLE) {
                $filamentField = $filamentField
                    ->multiple()
                    ->live()
                    ->required()
                    ->default([]);
            } elseif ($fieldData->type === FilamentFieldTypeEnum::CHECKBOX) {
                $filamentField = $filamentField
                    ->default(false);
            } elseif ($fieldData->type === FilamentFieldTypeEnum::CHECKBOX_LIST) {
                $filamentField = $filamentField
                    ->default([]);
            } elseif ($fieldData->type === FilamentFieldTypeEnum::REPEATER) {
                $filamentField = $filamentField
                    ->schema(function () use ($fieldData) {
                        $schema = [];
                        foreach ($fieldData->schema ?? [] as $index => $subField) {
                            $subFieldId = $subField['id'] ?? $fieldData->id.'_'.$subField['type'].'_'.$index;
                            $subFieldComponent = FilamentFieldTypeEnum::fromString($subField['type'])->className()::make($subFieldId);

                            if (isset($subField['label'])) {
                                $subFieldComponent = $subFieldComponent->label(FieldLabel::toHtml($subField['label']));
                            }

                            if (isset($subField['required']) && $subField['required']) {
                                $subFieldComponent = $subFieldComponent->required();
                            }

                            if (isset($subField['options'])) {
                                $subFieldComponent = $subFieldComponent->options(array_combine($subField['options'], $subField['options']));
                            }

                            if (isset($subField['hint'])) {
                                $subFieldComponent = $subFieldComponent->hint($subField['hint']);
                            }

                            if (isset($subField['rules'])) {
                                $subFieldComponent = $subFieldComponent->rules($subField['rules']);
                            }

                            $schema[] = $subFieldComponent;
                        }

                        return $schema;
                    })
                    ->default([])
                    ->live();
            }

            if ($fieldData->type === FilamentFieldTypeEnum::RICH_EDITOR) {
                $filamentField = $filamentField->disableToolbarButtons(['attachFiles']);
            }

            array_push($schema, $filamentField);
        }

        return $schema;
    }

    public function parseField(Field $filamentField, array $fieldData): Field
    {
        if (isset($fieldData['label'])) {
            $filamentField = $filamentField
                ->label(FieldLabel::toHtml($fieldData['label']));
        }

        if (isset($fieldData['required']) && $fieldData['required']) {
            $filamentField = $filamentField
                ->required();
        }

        if (isset($fieldData['options'])) {
            $filamentField = $filamentField
                ->options($fieldData['options']);
        }

        if (isset($fieldData['hint'])) {
            $filamentField = $filamentField
                ->hint($fieldData['hint']);
        }

        if (isset($fieldData['rules'])) {
            $filamentField = $filamentField
                ->rules($fieldData['rules']);
        }

        return $filamentField;
    }

    public function create()
    {
        $formState = $this->form->getState();

        if ($this->preview) {
            return;
        }

        $entry = [];

        foreach ($formState as $key => $value) {
            /** @var FilamentFormField|null $field */
            $field = $this->filamentForm
                ->filamentFormFields
                ->find($key);

            if (! $field) {
                continue;
            }

            if ($field->type === FilamentFieldTypeEnum::REPEATER) {
                if (is_array($value)) {
                    foreach ($value as $index => $repeaterEntry) {
                        if (! is_array($repeaterEntry)) {
                            continue;
                        }

                        foreach ($repeaterEntry as $subKey => $subValue) {
                            // Extract the index from the key (e.g., "47_TEXT_0" -> "0")
                            preg_match('/_(\d+)$/', $subKey, $matches);
                            $fieldIndex = $matches[1] ?? 0;

                            // Get the field from the schema using the index
                            $subField = $field->schema[$fieldIndex] ?? null;

                            if (! $subField) {
                                continue;
                            }

                            $repeaterLabel = str_replace(' ', '_', strtolower($field->label));
                            $fieldLabel = str_replace(' ', '_', strtolower($subField['label']));

                            array_push($entry, [
                                'type' => FilamentFieldTypeEnum::fromString($subField['type'])->fieldName(),
                                'field' => $subField['label'].' ('.($index + 1).')',
                                'answer' => $subValue,
                                'field_id' => "{$repeaterLabel}_{$fieldLabel}_".($index + 1),
                            ]);
                        }
                    }
                }
            } else {
                $valueData = $this->parseValue($field, $value);

                array_push($entry, [
                    'type' => $field->type->fieldName(),
                    'field' => $field->label,
                    'answer' => $valueData,
                    'field_id' => $field->id,
                ]);
            }
        }

        if (Auth::check()) {
            $entryModel = $this->persistFormEntry($entry);
        } else {
            $entryModel = FilamentFormUser::create(
                [
                    'filament_form_id' => $this->filamentForm->id,
                    'entry' => $entry,
                ],
            );
        }

        // Handle file uploads
        foreach ($this->filamentForm->filamentFormFields as $field) {
            /** @var FilamentFormField $field */
            if ($field->type === FilamentFieldTypeEnum::FILE_UPLOAD) {
                $fileKey = $field->id;
                $fileData = $this->data[$fileKey] ?? null;

                if ($fileData && is_array($fileData)) {
                    $temporaryFile = collect($fileData)->first();
                    if ($temporaryFile instanceof TemporaryUploadedFile) {
                        // Remove existing media with the same field_id
                        $entryModel->getMedia()
                            ->filter(fn ($media) => $media->getCustomProperty('field_id') === $field->id)
                            ->each(fn ($media) => $media->delete());

                        $media = $entryModel->addMedia($temporaryFile->getRealPath())
                            ->withCustomProperties([
                                'field_label' => $field->label,
                                'field_id' => $field->id,
                                'original_name' => $temporaryFile->getClientOriginalName(),
                            ])
                            ->toMediaCollection();
                    }
                }
            }
        }

        // dispatch laravel event and livewire event
        event(new EntrySaved($entryModel));
        $this->dispatch('entrySaved', $entryModel->id);

        if ($this->blockRedirect) {
            return;
        }

        if ($this->filamentForm->redirect_url) {
            return redirect($this->filamentForm->redirect_url);
        } else {
            // For guest submissions, use a signed temporary URL
            // For authenticated users, use a regular route (policy will handle authorization)
            if ($entryModel->user_id === null) {
                return redirect()->to(
                    URL::temporarySignedRoute(
                        config('filament-form-builder.filament-form-user-show-route'),
                        now()->addDays(7), // Link expires in 7 days
                        ['entry' => $entryModel->id]
                    )
                );
            }

            return redirect()
                ->route(config('filament-form-builder.filament-form-user-show-route'), $entryModel);
        }
    }

    public function parseValue(FilamentFormField $field, string|array|null $value): string|array
    {
        if ($value === null && ! $field->type->isBool()) {
            return '';
        }

        if ($field->type === FilamentFieldTypeEnum::REPEATER) {
            return $value;
        }

        $valueData = '';

        if ($field->type->hasOptions() && is_array($value)) {
            $valueData = $this->extractMultiSelectValue($value, $field->options);
        } elseif ($field->type->hasOptions() && ! is_array($value)) {
            $valueData = $field->options[$value];
        } elseif ($field->type->isBool()) {
            $valueData = (bool) $value ? 'true' : 'false';
        } else {
            $valueData = $value;
        }

        return $valueData;
    }

    public static function extractMultiSelectValue(array $value, array $options): string
    {
        $valuesArray = array_map(function ($value) use ($options) {
            return $options[$value];
        }, $value);

        return implode(', ', $valuesArray);
    }

    /**
     * @param  array<int, array<string, mixed>>  $entry
     */
    protected function persistFormEntry(array $entry): FilamentFormUser
    {
        $attributes = [
            'user_id' => Auth::user()->id ?? null,
            'filament_form_id' => $this->filamentForm->id,
        ];

        if ($this->allowMultipleSubmissions) {
            return FilamentFormUser::create([
                ...$attributes,
                'entry' => $entry,
            ]);
        }

        return FilamentFormUser::updateOrCreate(
            [
                'user_id' => $attributes['user_id'],
                'filament_form_id' => $attributes['filament_form_id'],
            ],
            [
                'entry' => $entry,
            ],
        );
    }

    public function render()
    {
        /** @phpstan-ignore-next-line */
        return view('filament-form-builder::livewire.filament-form.show');
    }
}
