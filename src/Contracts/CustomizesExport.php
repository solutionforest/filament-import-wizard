<?php

declare(strict_types=1);

namespace SolutionForest\FilamentImportWizard\Contracts;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Implement on an importer whose columns are not attributes of the listed records,
 * e.g. one file row per entry with a column per language while the list shows one
 * record per language. Export then asks the importer for the rows and the values.
 */
interface CustomizesExport
{
    /**
     * The records to export, from the list's query (filters, search and sorting applied)
     * or the model's query. Narrow or extend the given query: it carries the tenant scope
     * of a panel with tenancy, and a fresh query would export every tenant's records.
     *
     * @param  Builder<Model>  $query
     * @return Builder<Model>
     */
    public static function modifyExportQuery(Builder $query): Builder;

    /**
     * The value of one column for one record; formatted like any other value.
     */
    public static function resolveExportValue(Model $record, string $column): mixed;
}
