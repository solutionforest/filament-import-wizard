<?php

declare(strict_types=1);

namespace SolutionForest\FilamentImportWizard\Contracts;

/**
 * Implement on an importer whose rows are each atomic (every row writes in its own
 * transaction) and safe to repeat (a row imported twice ends the same, e.g. updates
 * by a key). Its queued slices then commit row by row instead of wrapping the whole
 * slice in one transaction.
 *
 * On PostgreSQL a long slice transaction holding many nested transactions (savepoints)
 * slows down every query in it, so a slice of rows that each open several savepoints
 * can run twice as fast this way. If a worker dies mid-slice, the retried slice repeats
 * the rows already written; the counters and failed rows are still written once, at
 * the end of the slice.
 */
interface CommitsRowsIndividually {}
