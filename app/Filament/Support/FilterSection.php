<?php

namespace App\Filament\Support;

use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;

/**
 * A headed group in a table's filters form. A filter that is hidden, such as
 * Client outside multi-client mode, is not in a table's `$filters` at all, so
 * a group picks only the ones it is given and drops out when none are left.
 */
class FilterSection
{
    /**
     * @param  array<string, Component>  $filters
     * @param  list<string>  $names
     */
    public static function make(string $heading, array $filters, array $names, int $columns = 4): ?Section
    {
        $picked = array_values(array_filter(array_map(
            fn (string $name): ?Component => $filters[$name] ?? null,
            $names,
        )));

        if ($picked === []) {
            return null;
        }

        return Section::make($heading)
            ->compact()
            ->columns($columns)
            ->columnSpanFull()
            ->schema($picked);
    }
}
