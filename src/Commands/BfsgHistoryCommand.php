<?php

namespace ItsJustVita\LaravelBfsg\Commands;

use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use ItsJustVita\LaravelBfsg\Commands\Concerns\ExitsWithOperationalErrors;
use ItsJustVita\LaravelBfsg\Models\BfsgReport;
use ItsJustVita\LaravelBfsg\Persistence\ReportRepository;
use ItsJustVita\LaravelBfsg\Support\Sanitizer;
use Symfony\Component\Console\Formatter\OutputFormatter;

class BfsgHistoryCommand extends Command
{
    use ExitsWithOperationalErrors;

    /** Invalid options, a missing table or a database error (1 stays free for findings-style failures). */
    public const OPERATIONAL_ERROR = 2;

    protected $signature = 'bfsg:history
                            {--url= : Filter by URL}
                            {--limit=20 : Number of reports to show}
                            {--trend : Show score trend for a URL}
                            {--cleanup : Delete old reports}
                            {--days=30 : Days to keep when using --cleanup}';

    protected $description = 'View accessibility check history and trends';

    public function handle(ReportRepository $repository): int
    {
        if (! $repository->isMigrated()) {
            $this->error('The bfsg tables with the v3 columns are missing: run php artisan migrate');

            return self::OPERATIONAL_ERROR;
        }

        $name = $this->option('cleanup') ? 'days' : 'limit';

        if (! preg_match('/^[1-9][0-9]{0,5}$/', (string) $this->option($name))) {
            $this->error("The --{$name} option must be a positive integer of at most 6 digits, got: ".self::escape((string) $this->option($name)));

            return self::OPERATIONAL_ERROR;
        }

        try {
            return $this->dispatch();
        } catch (QueryException $e) {
            $this->error('Database error: '.self::escape($e->getMessage()));

            return self::OPERATIONAL_ERROR;
        }
    }

    private function dispatch(): int
    {
        if ($this->option('cleanup')) {
            if ($this->option('trend')) {
                $this->error('--cleanup cannot be combined with --trend.');

                return self::OPERATIONAL_ERROR;
            }

            return $this->cleanup();
        }

        if ($this->option('trend')) {
            return $this->showTrend();
        }

        return $this->listReports();
    }

    protected function listReports(): int
    {
        $query = BfsgReport::query()->latest();

        if ($url = $this->option('url')) {
            $query->forUrl($url);
        }

        $reports = $query->limit((int) $this->option('limit'))->get();

        if ($reports->isEmpty()) {
            $this->info('No reports found.');

            return Command::SUCCESS;
        }

        $rows = $reports->map(fn ($r) => [
            $r->id,
            self::escape(Str::limit(Sanitizer::terminal((string) $r->url), 50)),
            $r->total_violations,
            $this->score($r->score),
            $r->grade,
            $r->created_at->format('Y-m-d H:i'),
        ])->toArray();

        $this->table(
            ['ID', 'URL', 'Violations', 'Score', 'Grade', 'Date'],
            $rows
        );

        return Command::SUCCESS;
    }

    protected function showTrend(): int
    {
        $url = $this->option('url');

        if (! $url) {
            $this->error('The --url option is required when using --trend');

            return self::OPERATIONAL_ERROR;
        }

        // The latest N reports, shown oldest first so the trend reads left to right.
        $reports = BfsgReport::forUrl($url)
            ->latest()
            ->latest('id')
            ->limit((int) $this->option('limit'))
            ->get()
            ->reverse()
            ->values();

        if ($reports->isEmpty()) {
            $this->info('No reports found for: '.self::escape($url));

            return Command::SUCCESS;
        }

        $this->info('Score trend for: '.self::escape($url));
        $this->newLine();

        $sets = $this->analyzerSets($reports->all());
        $full = $this->largestSet($sets);
        $reference = $sets[$reports->count() - 1] ?? $full;
        $partial = array_map(fn (array $set) => $set !== $full, $sets);

        $rows = $reports->map(fn ($r, $i) => [
            $r->created_at->format('Y-m-d H:i'),
            $this->score($r->score),
            $r->grade,
            $r->total_violations,
            ...($partial[$i] || in_array(true, $partial, true) ? [$partial[$i] ? self::escape(Str::limit('partial: '.implode(', ', $sets[$i]), 24)) : ''] : []),
        ])->toArray();

        $this->table(
            ['Date', 'Score', 'Grade', 'Violations', ...(in_array(true, $partial, true) ? ['Analyzers'] : [])],
            $rows
        );

        $comparable = $reports->filter(fn ($r, $i) => $sets[$i] === $reference)->values();

        if ($comparable->count() >= 2) {
            $first = (int) round($comparable->first()->score);
            $last = (int) round($comparable->last()->score);
            $diff = $last - $first;
            $direction = $diff > 0 ? 'improved' : ($diff < 0 ? 'declined' : 'unchanged');
            $this->info('Trend: '.$direction.' by '.abs($diff).' points');
        }

        return Command::SUCCESS;
    }

    /**
     * The sorted analyzer names of each report (`metadata.analyzers`). Two runs are comparable when these lists are
     * equal; a row without the key (stored by 3.1.x) counts as a full run: it takes the largest set present in the
     * window, so it is comparable with that set and with other rows without the key.
     *
     * @param  list<BfsgReport>  $reports
     * @return list<list<string>>
     */
    private function analyzerSets(array $reports): array
    {
        $sets = array_map(function (BfsgReport $report): ?array {
            $names = $report->metadata['analyzers'] ?? null;

            if (! is_array($names) || ! array_is_list($names) || array_filter($names, 'is_string') !== $names) {
                return null;
            }

            sort($names);

            return $names;
        }, $reports);

        $largest = $this->largestSet(array_values(array_filter($sets, fn (?array $set) => $set !== null)));

        return array_map(fn (?array $set) => $set ?? $largest, $sets);
    }

    /**
     * @param  list<list<string>>  $sets
     * @return list<string> the set with the most analyzers; the latest of equals
     */
    private function largestSet(array $sets): array
    {
        $largest = [];

        foreach ($sets as $set) {
            if (count($set) >= count($largest)) {
                $largest = $set;
            }
        }

        return $largest;
    }

    protected function cleanup(): int
    {
        $days = (int) $this->option('days');
        $query = BfsgReport::query()->where('created_at', '<', now()->subDays($days));
        $url = $this->option('url');

        if (is_string($url) && $url !== '') {
            $query->forUrl($url);
        } else {
            $url = null;
        }

        $deleted = $query->delete();
        $scope = $url === null ? '' : ' for '.self::escape($url);

        if ($deleted === 0) {
            $this->info('No old reports to clean up'.$scope.'.');

            return Command::SUCCESS;
        }

        $this->info("Deleted {$deleted} reports{$scope} older than {$days} days.");

        return Command::SUCCESS;
    }

    /** Stored URLs and options are page or user text: control characters out, one line (no "::command" lines for CI), then formatter tags. */
    private static function escape(string $text): string
    {
        return OutputFormatter::escape((string) preg_replace('/\s*\R\s*/u', ' ', Sanitizer::terminal($text)));
    }

    /** Scores are whole numbers (ScoreCalculator); the decimal column may still hold v2 fractions. */
    protected function score(float|int|string|null $score): string
    {
        return (int) round((float) $score).'%';
    }
}
