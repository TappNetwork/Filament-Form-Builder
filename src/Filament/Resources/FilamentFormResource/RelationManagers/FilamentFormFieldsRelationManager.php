<?php

namespace Tapp\FilamentFormBuilder\Filament\Resources\FilamentFormResource\RelationManagers;

use Closure;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\RecordActionsPosition;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection as SupportCollection;
use Tapp\FilamentFormBuilder\Enums\FilamentFieldTypeEnum;
use Tapp\FilamentFormBuilder\Models\FilamentFormField;
use Tapp\FilamentFormBuilder\Support\FieldLabel;
use Tapp\FilamentFormBuilder\Support\FieldLabelUniqueness;
use Tapp\FilamentFormBuilder\Support\OptionsEditor;

class FilamentFormFieldsRelationManager extends RelationManager
{
    protected static string $relationship = 'filamentFormFields';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __(config('filament-form-builder.admin-panel-filament-form-field-name-plural'));
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->columns(2)
            ->components([
                Grid::make(3)
                    ->schema([
                        Select::make('type')
                            ->options(function () {
                                return collect(FilamentFieldTypeEnum::cases())
                                    ->mapWithKeys(fn ($type) => [$type->name => $type->fieldName()])
                                    ->sortBy(fn ($label, $key) => $label)
                                    ->toArray();
                            })
                            ->required()
                            ->live()
                            ->afterStateUpdated(function (Set $set, Get $get, ?string $state): void {
                                OptionsEditor::syncOptionsState($set, $state, $get('options'));
                            })
                            ->columnSpan(1),
                        TextInput::make('order')
                            ->default(function () {
                                return $this->getOwnerRecord()->filamentFormFields()->count() + 1;
                            })
                            ->numeric()
                            ->columnSpan(1),
                        Toggle::make('required')
                            ->inline(false)
                            ->visible(function (Get $get) {
                                return $get('type') !== FilamentFieldTypeEnum::REPEATER->name
                                    && $get('type') !== FilamentFieldTypeEnum::HEADING->name;
                            })
                            ->columnSpan(1),
                    ])
                    ->columnSpanFull(),
                Toggle::make('rich_label')
                    ->label('Format label')
                    ->helperText('Use headings, lists, bold text and links, for agreements or long instructions.')
                    ->live()
                    ->formatStateUsing(fn (?Model $record): bool => FieldLabel::isRich($record?->getAttribute('label')))
                    ->visible(fn (Get $get): bool => self::supportsRichLabel($get('type')))
                    ->columnSpanFull(),
                Textarea::make('label')
                    ->required()
                    ->label(function (Get $get) {
                        return $get('type') === FilamentFieldTypeEnum::HEADING->name ? 'Heading' : 'Label';
                    })
                    ->rule(fn (?Model $record): Closure => $this->uniqueLabelRule($record))
                    ->visible(fn (Get $get): bool => ! self::usesRichLabel($get))
                    ->columnSpanFull(),
                RichEditor::make('rich_label_content')
                    ->label('Label')
                    ->required()
                    ->rule(fn (?Model $record): Closure => $this->uniqueLabelRule($record))
                    ->toolbarButtons([
                        ['bold', 'italic', 'underline', 'link'],
                        ['h2', 'h3'],
                        ['bulletList', 'orderedList', 'blockquote'],
                        ['undo', 'redo'],
                    ])
                    ->formatStateUsing(fn (?Model $record): ?string => FieldLabel::toEditorHtml($record?->getAttribute('label')))
                    ->visible(fn (Get $get): bool => self::usesRichLabel($get))
                    ->columnSpanFull(),
                self::optionsEditor(),
                Textarea::make('hint')
                    ->label(function (Get $get) {
                        return $get('type') === FilamentFieldTypeEnum::HEADING->name ? 'Subheading' : 'Hint';
                    })
                    ->columnSpanFull(),
                // TagsInput::make('rules')
                //     ->placeholder('Add rules')
                //     ->hint('view list of available rules here, https://laravel.com/docs/11.x/validation#available-validation-rules')
                //     ->visible(function (Get $get) {
                //         return $get('type') !== FilamentFieldTypeEnum::REPEATER->name
                //             && $get('type') !== FilamentFieldTypeEnum::HEADING->name;
                //     }),
                Repeater::make('schema')
                    ->label('Fields')
                    ->schema([
                        Grid::make(2)
                            ->schema([
                                Select::make('type')
                                    ->options(function () {
                                        $options = collect(FilamentFieldTypeEnum::cases())
                                            ->filter(fn ($type) => $type !== FilamentFieldTypeEnum::REPEATER)
                                            ->mapWithKeys(fn ($type) => [$type->name => $type->fieldName()])
                                            ->toArray();

                                        return $options;
                                    })
                                    ->required()
                                    ->live()
                                    ->afterStateUpdated(function (Set $set, Get $get, ?string $state): void {
                                        OptionsEditor::syncOptionsState($set, $state, $get('options'));
                                    })
                                    ->columnSpan(1),
                                Toggle::make('required')
                                    ->inline(false)
                                    ->columnSpan(1),
                            ])
                            ->columnSpanFull(),
                        Textarea::make('label')
                            ->required()
                            ->columnSpanFull(),
                        self::optionsEditor(),
                        Textarea::make('hint')
                            ->columnSpanFull(),
                        // TagsInput::make('rules')
                        //     ->placeholder('Add rules')
                        //     ->hint('view list of available rules here, https://laravel.com/docs/11.x/validation#available-validation-rules'),
                    ])
                    ->columns(2)
                    ->columnSpanFull()
                    ->visible(function (Get $get) {
                        return $get('type') === FilamentFieldTypeEnum::REPEATER->name;
                    }),
            ]);
    }

    public function table(Table $table): Table
    {
        $form = $this->getOwnerRecord();

        return $table
            ->recordTitleAttribute('label')
            ->heading(config('filament-form-builder.admin-panel-filament-form-field-name-plural'))
            ->modelLabel(config('filament-form-builder.admin-panel-filament-form-field-name'))
            ->reorderable('order')
            ->columns([
                TextColumn::make('label')
                    ->formatStateUsing(fn (?string $state): string => FieldLabel::toPlainText((string) $state))
                    ->limit(60)
                    ->tooltip(function (TextColumn $column): ?string {
                        $state = $column->getState();
                        $state = is_string($state) ? FieldLabel::toPlainText($state) : $state;

                        if (! is_string($state) || strlen($state) <= $column->getCharacterLimit()) {
                            return null;
                        }

                        return $state;
                    }),
                TextColumn::make('order')
                    ->numeric()
                    ->sortable(),
                TextColumn::make('type')
                    ->formatStateUsing(function ($record) {
                        return $record->type->fieldName();
                    }),
                IconColumn::make('required')
                    ->sortable()
                    ->getStateUsing(function ($record) {
                        return (bool) $record->required;
                    })
                    ->boolean(),
                IconColumn::make('is_hidden')
                    ->label('Hidden')
                    ->tooltip('Hidden from participants. Past answers are kept.')
                    ->boolean()
                    ->trueIcon('heroicon-o-eye-slash')
                    ->falseIcon('')
                    ->trueColor('warning'),
            ])
            ->headerActions([
                CreateAction::make()
                    ->visible(function () use ($form) {
                        return ! $form->locked;
                    })
                    ->mutateDataUsing(fn (array $data): array => FieldLabel::fromEditorData($data))
                    ->label('Create Field'),
                Action::make('lock_fields')
                    ->requiresConfirmation()
                    ->modalHeading('Lock Form Fields. Doing this will lock the forms fields and new fields will no longer be able to be changed or edited')
                    ->visible(function () use ($form) {
                        return ! $form->locked;
                    })
                    ->action(function () use ($form) {
                        $form->update([
                            'locked' => true,
                        ]);
                    }),
                Action::make('unlock_fields')
                    ->requiresConfirmation()
                    ->modalHeading('Unlock Form Fields. Changing fields after entries has been made can cause inconsistencies for prexisting entries')
                    ->visible(function () use ($form) {
                        return $form->locked;
                    })
                    ->action(function () use ($form) {
                        $form->update([
                            'locked' => false,
                        ]);
                    }),
            ])
            ->recordActions([
                ActionGroup::make([
                    Action::make('hide')
                        ->label('Hide from participants')
                        ->icon('heroicon-o-eye-slash')
                        ->visible(fn (Model $record): bool => ! $record->getAttribute('is_hidden'))
                        ->requiresConfirmation()
                        ->modalDescription('Participants will no longer see this field. Answers already submitted are kept in entries and exports.')
                        ->action(fn (Model $record) => $record->update(['is_hidden' => true])),
                    Action::make('show')
                        ->label('Show to participants')
                        ->icon('heroicon-o-eye')
                        ->visible(fn (Model $record): bool => (bool) $record->getAttribute('is_hidden'))
                        ->action(function (Model $record): void {
                            if (self::notifyIfBlockedFromShowing(collect([$record]))) {
                                return;
                            }

                            $record->update(['is_hidden' => false]);
                        }),
                    EditAction::make()
                        ->visible(function () use ($form) {
                            return ! $form->locked;
                        })
                        ->mutateDataUsing(fn (array $data): array => FieldLabel::fromEditorData($data)),
                    DeleteAction::make()
                        ->visible(function () use ($form) {
                            return ! $form->locked;
                        }),
                ]),
            ], position: RecordActionsPosition::BeforeColumns)
            ->toolbarActions([
                BulkActionGroup::make([
                    BulkAction::make('hide')
                        ->label('Hide from participants')
                        ->icon('heroicon-o-eye-slash')
                        ->requiresConfirmation()
                        ->modalDescription('Participants will no longer see these fields. Answers already submitted are kept in entries and exports.')
                        ->action(fn (Collection $records) => $records->each->update(['is_hidden' => true]))
                        ->deselectRecordsAfterCompletion(),
                    BulkAction::make('show')
                        ->label('Show to participants')
                        ->icon('heroicon-o-eye')
                        ->action(function (Collection $records): void {
                            if (self::notifyIfBlockedFromShowing($records)) {
                                return;
                            }

                            $records->each->update(['is_hidden' => false]);
                        })
                        ->deselectRecordsAfterCompletion(),
                    DeleteBulkAction::make()
                        ->visible(function () use ($form) {
                            return ! $form->locked;
                        }),
                ]),
            ]);
    }

    private function uniqueLabelRule(?Model $record): Closure
    {
        return FieldLabelUniqueness::rule(
            $this->getOwnerRecord()->getKey(),
            $record instanceof FilamentFormField ? $record : null,
        );
    }

    /**
     * @param  SupportCollection<int, Model>  $records
     */
    private static function notifyIfBlockedFromShowing(SupportCollection $records): bool
    {
        $blocked = FieldLabelUniqueness::blockedFromShowing($records);

        if ($blocked->isEmpty()) {
            return false;
        }

        Notification::make()
            ->title('Nothing was shown')
            ->body('These labels would appear twice on the form: '.$blocked->map(fn (FilamentFormField $field): string => '"'.FieldLabel::toPlainText((string) $field->label).'"')->implode(', ').'. Change a label or keep one of them hidden.')
            ->danger()
            ->send();

        return true;
    }

    /**
     * Headings render their label as a title and repeaters as a group name, so only regular fields get rich labels.
     */
    public static function supportsRichLabel(mixed $type): bool
    {
        $type = $type instanceof FilamentFieldTypeEnum ? $type->name : $type;

        return $type !== FilamentFieldTypeEnum::HEADING->name
            && $type !== FilamentFieldTypeEnum::REPEATER->name;
    }

    private static function usesRichLabel(Get $get): bool
    {
        return (bool) $get('rich_label') && self::supportsRichLabel($get('type'));
    }

    private static function optionsEditor(): Grid
    {
        return Grid::make(1)
            ->schema(fn (Get $get): array => OptionsEditor::components($get('type')))
            ->columnSpanFull();
    }
}
