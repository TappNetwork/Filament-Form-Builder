<?php

namespace Tapp\FilamentFormBuilder\Support;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Tapp\FilamentFormBuilder\Models\FilamentFormField;

/**
 * Entries and exports are keyed by label, so two visible fields with the same label on one form
 * read as one question. Hidden fields never count, so a retired question can be replaced.
 */
final class FieldLabelUniqueness
{
    public static function rule(int|string $formId, ?FilamentFormField $editing = null): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($formId, $editing): void {
            if ($editing?->is_hidden) {
                return;
            }

            $label = is_array($value) ? self::documentText($value) : $value;

            if (! is_string($label)) {
                return;
            }

            $key = FieldLabel::comparisonKey($label);

            if ($key === '') {
                return;
            }

            $duplicate = self::visibleFields($formId)
                ->first(fn (FilamentFormField $field): bool => (int) $field->getKey() !== (int) $editing?->getKey()
                    && FieldLabel::comparisonKey((string) $field->label) === $key);

            if ($duplicate !== null) {
                $fail("Another visible field on this form (order {$duplicate->order}) already has this label. Change the label, or hide that field first.");
            }
        };
    }

    /**
     * The hidden fields among $fields that would duplicate a visible field, or each other, once shown.
     *
     * @param  Collection<int, Model>  $fields
     * @return Collection<int, FilamentFormField>
     */
    public static function blockedFromShowing(Collection $fields): Collection
    {
        return $fields
            ->filter(fn ($field): bool => $field instanceof FilamentFormField && $field->is_hidden)
            ->groupBy('filament_form_id')
            ->flatMap(function (Collection $candidates, int|string $formId): Collection {
                $visibleKeys = self::visibleFields((int) $formId)
                    ->map(fn (FilamentFormField $field): string => FieldLabel::comparisonKey((string) $field->label));
                $candidateKeys = $candidates->countBy(fn (FilamentFormField $field): string => FieldLabel::comparisonKey((string) $field->label));

                return $candidates->filter(function (FilamentFormField $field) use ($visibleKeys, $candidateKeys): bool {
                    $key = FieldLabel::comparisonKey((string) $field->label);

                    return $visibleKeys->contains($key) || $candidateKeys[$key] > 1;
                });
            })
            ->values();
    }

    /**
     * The rich label editor hands validation its TipTap document, not the HTML it saves.
     *
     * @param  array<mixed>  $node
     */
    private static function documentText(array $node): string
    {
        if (($node['type'] ?? null) === 'text') {
            return (string) ($node['text'] ?? '');
        }

        $text = collect($node['content'] ?? [])
            ->map(fn (mixed $child): string => is_array($child) ? self::documentText($child) : '')
            ->implode('');

        return ($node['type'] ?? null) === 'doc' ? $text : $text."\n";
    }

    /**
     * @return Collection<int, FilamentFormField>
     */
    private static function visibleFields(int|string $formId): Collection
    {
        return FilamentFormField::query()
            ->where('filament_form_id', $formId)
            ->visible()
            ->get(['id', 'filament_form_id', 'label', 'order']);
    }
}
