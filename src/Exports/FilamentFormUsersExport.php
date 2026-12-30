<?php

namespace Tapp\FilamentFormBuilder\Exports;

use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Maatwebsite\Excel\Concerns\FromQuery;
use Maatwebsite\Excel\Concerns\WithCustomChunkSize;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Tapp\FilamentFormBuilder\Models\FilamentForm;
use Tapp\FilamentFormBuilder\Models\FilamentFormUser;
use Tapp\FilamentFormBuilder\Support\FieldLabel;

class FilamentFormUsersExport implements FromQuery, WithCustomChunkSize, WithHeadings, WithMapping
{
    public FilamentForm $form;

    /** @var Builder<FilamentFormUser> */
    protected Builder $entriesQuery;

    /** @var list<string>|null */
    protected ?array $cachedHeadings = null;

    /** @var list<string>|null */
    protected ?array $cachedQuestionHeadings = null;

    /**
     * @param  Collection<int, FilamentFormUser>|Builder<FilamentFormUser>  $entries
     */
    public function __construct(Collection|Builder $entries, ?FilamentForm $form = null)
    {
        $this->entriesQuery = $this->resolveQuery($entries);

        $formId = $form !== null ? $form->id : $this->entriesQuery->clone()->value('filament_form_id');

        $this->form = $form instanceof FilamentForm && $form->exists
            ? $form->loadMissing('filamentFormFields')
            : ($formId
                ? FilamentForm::where('id', $formId)->with('filamentFormFields')->firstOrFail()
                : new FilamentForm);
    }

    /**
     * @return Builder<FilamentFormUser>
     */
    public function query(): Builder
    {
        return $this->entriesQuery->clone()->with('user');
    }

    public function chunkSize(): int
    {
        return 200;
    }

    public function map($entry): array
    {
        $mapping = [
            $this->escapeCsvCell($entry->user->name ?? 'Guest'),
            $entry->created_at,
            $entry->updated_at,
        ];

        $entryAnswers = collect($entry->entry)->mapWithKeys(function ($fieldEntry) {
            return [FieldLabel::toPlainText((string) $fieldEntry['field']) => $fieldEntry['answer']];
        });

        foreach ($this->questionHeadings() as $heading) {
            $answer = $entryAnswers->get($heading);

            if (is_array($answer)) {
                $mapping[] = $this->escapeCsvCell(json_encode($answer));
            } else {
                $mapping[] = $this->escapeCsvCell($answer ?? '');
            }
        }

        return $mapping;
    }

    public function headings(): array
    {
        return $this->cachedHeadings ??= array_map(
            fn (string $heading): string => $this->escapeCsvCell($heading),
            array_merge(['name', 'created_at', 'updated_at'], $this->questionHeadings()),
        );
    }

    /**
     * @return list<string>
     */
    protected function questionHeadings(): array
    {
        if ($this->cachedQuestionHeadings !== null) {
            return $this->cachedQuestionHeadings;
        }

        $labels = [];
        $seen = [];

        foreach ($this->entriesQuery->clone()->select(['id', 'entry'])->orderBy('id')->cursor() as $entry) {
            foreach ($entry->entry ?? [] as $fieldEntry) {
                if (! isset($fieldEntry['field'])) {
                    continue;
                }

                $label = FieldLabel::toPlainText((string) $fieldEntry['field']);

                if (! isset($seen[$label])) {
                    $seen[$label] = true;
                    $labels[] = $label;
                }
            }
        }

        if ($labels === [] && $this->form->exists) {
            foreach ($this->form->filamentFormFields as $field) {
                $label = FieldLabel::toPlainText((string) $field->getAttribute('label'));

                if (! isset($seen[$label])) {
                    $seen[$label] = true;
                    $labels[] = $label;
                }
            }
        }

        return $this->cachedQuestionHeadings = $labels;
    }

    protected function escapeCsvCell(mixed $value): mixed
    {
        if ($value instanceof DateTimeInterface || $value === null || is_bool($value) || is_int($value) || is_float($value)) {
            return $value;
        }

        if (! is_string($value)) {
            $value = (string) $value;
        }

        if ($value === '' || $this->isPlainNegativeNumber($value)) {
            return $value;
        }

        return $this->needsFormulaEscape($value) ? "'".$value : $value;
    }

    protected function isPlainNegativeNumber(string $value): bool
    {
        return preg_match('/^\s*-\d+(?:\.\d+)?\s*$/', $value) === 1;
    }

    protected function needsFormulaEscape(string $value): bool
    {
        if (in_array($value[0], ["\t", "\r", "\n"], true)) {
            return true;
        }

        $length = strlen($value);

        for ($index = 0; $index < $length; $index++) {
            $character = $value[$index];
            $ordinal = ord($character);

            if ($character === ' ' || $character === "\t" || $character === "\r" || $character === "\n" || $ordinal < 32 || $ordinal === 127) {
                continue;
            }

            return in_array($character, ['=', '+', '-', '@'], true);
        }

        return false;
    }

    /**
     * @param  Collection<int, FilamentFormUser>|Builder<FilamentFormUser>  $entries
     * @return Builder<FilamentFormUser>
     */
    protected function resolveQuery(Collection|Builder $entries): Builder
    {
        if ($entries instanceof Builder) {
            $query = $entries->clone();
        } else {
            $ids = $entries->modelKeys();
            $query = FilamentFormUser::query()->whereIn('id', $ids === [] ? [0] : $ids);

            if ($ids !== []) {
                $cases = collect($ids)
                    ->values()
                    ->map(fn (int|string $id, int $index): string => 'when '.(int) $id.' then '.$index)
                    ->implode(' ');

                $query->orderByRaw('case id '.$cases.' end');
            }
        }

        $query->orderBy($query->getModel()->getQualifiedKeyName());

        return $query;
    }
}
