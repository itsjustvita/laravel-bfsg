<?php

namespace ItsJustVita\LaravelBfsg\Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use ItsJustVita\LaravelBfsg\Bfsg;
use ItsJustVita\LaravelBfsg\Models\BfsgReport;
use ItsJustVita\LaravelBfsg\Tests\Support\CapturedOutput;
use ItsJustVita\LaravelBfsg\Tests\TestCase;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;

class BfsgHistoryCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../../database/migrations');
    }

    public function test_command_exists(): void
    {
        $this->artisan('list')
            ->assertSuccessful()
            ->expectsOutputToContain('bfsg:history');
    }

    public function test_missing_tables_print_the_migrate_hint_and_exit_non_zero(): void
    {
        Schema::drop('bfsg_violations');
        Schema::drop('bfsg_reports');

        foreach ([[], ['--trend' => true, '--url' => 'https://example.com'], ['--cleanup' => true]] as $options) {
            $this->artisan('bfsg:history', $options)
                ->expectsOutputToContain('php artisan migrate')
                ->assertExitCode(2);
        }
    }

    public function test_shows_empty_message(): void
    {
        $this->artisan('bfsg:history')
            ->assertSuccessful()
            ->expectsOutputToContain('No reports found');
    }

    public function test_lists_reports(): void
    {
        BfsgReport::create(['url' => 'https://example.com', 'total_violations' => 5, 'score' => 82, 'grade' => 'B']);
        BfsgReport::create(['url' => 'https://other.com', 'total_violations' => 0, 'score' => 100, 'grade' => 'A+']);

        $this->artisan('bfsg:history')
            ->assertSuccessful()
            ->expectsOutputToContain('example.com')
            ->expectsOutputToContain('other.com');
    }

    public function test_filters_by_url(): void
    {
        BfsgReport::create(['url' => 'https://example.com', 'total_violations' => 5, 'score' => 82, 'grade' => 'B']);
        BfsgReport::create(['url' => 'https://other.com', 'total_violations' => 0, 'score' => 100, 'grade' => 'A+']);

        $this->artisan('bfsg:history', ['--url' => 'https://example.com'])
            ->assertSuccessful()
            ->expectsOutputToContain('example.com');
    }

    public function test_a_pasted_url_with_query_fragment_or_credentials_matches_its_stored_form(): void
    {
        BfsgReport::create(['url' => 'https://example.com/page', 'total_violations' => 5, 'score' => 82, 'grade' => 'B']);
        BfsgReport::create(['url' => 'https://other.com', 'total_violations' => 0, 'score' => 100, 'grade' => 'A+']);

        $this->artisan('bfsg:history', ['--url' => 'https://deploy:s3cret@example.com/page?utm_source=x#top'])
            ->assertSuccessful()
            ->expectsOutputToContain('example.com/page')
            ->doesntExpectOutputToContain('other.com');

        $this->artisan('bfsg:history', ['--url' => 'https://example.com/page?utm_source=x', '--trend' => true])
            ->assertSuccessful()
            ->expectsOutputToContain('Grade');
    }

    public function test_shows_trend(): void
    {
        $old = BfsgReport::create(['url' => 'https://example.com', 'total_violations' => 10, 'score' => 50, 'grade' => 'F']);
        $old->update(['created_at' => now()->subDays(3)]);

        $new = BfsgReport::create(['url' => 'https://example.com', 'total_violations' => 5, 'score' => 82, 'grade' => 'B']);
        $new->update(['created_at' => now()->subDay()]);

        $this->artisan('bfsg:history', ['--url' => 'https://example.com', '--trend' => true])
            ->assertSuccessful()
            ->expectsOutputToContain('trend');
    }

    public function test_trend_shows_the_latest_reports_in_chronological_order(): void
    {
        foreach ([[20, '2026-01-01 10:00'], [45, '2026-02-01 10:00'], [60, '2026-03-01 10:00'], [80, '2026-04-01 10:00']] as [$score, $date]) {
            BfsgReport::create(['url' => 'https://example.com', 'total_violations' => 1, 'score' => $score, 'grade' => 'C'])
                ->forceFill(['created_at' => $date])
                ->save();
        }

        $this->artisan('bfsg:history', ['--url' => 'https://example.com', '--trend' => true, '--limit' => 2])
            ->assertSuccessful()
            ->expectsTable(['Date', 'Score', 'Grade', 'Violations'], [
                ['2026-03-01 10:00', '60%', 'C', 1],
                ['2026-04-01 10:00', '80%', 'C', 1],
            ])
            ->expectsOutputToContain('Trend: improved by 20 points');
    }

    /** @param list<string>|null $analyzers null: a row stored by 3.1.x without the key */
    private function storeRun(float $score, string $date, ?array $analyzers): void
    {
        BfsgReport::create(['url' => 'https://example.com', 'total_violations' => 1, 'score' => $score, 'grade' => 'C', 'metadata' => $analyzers === null ? ['source' => 'bfsg:check'] : ['analyzers' => $analyzers]])
            ->forceFill(['created_at' => $date])
            ->save();
    }

    /** @return list<string> the analyzers of a run without --only/--except, sorted like the stored list */
    private function fullSet(): array
    {
        $keys = app(Bfsg::class)->keys();
        sort($keys);

        return $keys;
    }

    public function test_trend_line_compares_only_runs_with_the_same_analyzers(): void
    {
        $this->storeRun(70, '2026-01-01 10:00', $this->fullSet());
        $this->storeRun(100, '2026-02-01 10:00', ['headings']);
        $this->storeRun(80, '2026-03-01 10:00', $this->fullSet());

        $this->artisan('bfsg:history', ['--url' => 'https://example.com', '--trend' => true])
            ->assertSuccessful()
            ->expectsTable(['Date', 'Score', 'Grade', 'Violations', 'Analyzers'], [
                ['2026-01-01 10:00', '70%', 'C', 1, ''],
                ['2026-02-01 10:00', '100%', 'C', 1, 'partial: headings'],
                ['2026-03-01 10:00', '80%', 'C', 1, ''],
            ])
            ->expectsOutputToContain('Trend: improved by 10 points');
    }

    // An empty document is stored with no analyzers (nothing ran, nothing was filtered): it counts as a run of the full set.
    public function test_a_run_stored_for_an_empty_document_counts_as_a_full_run(): void
    {
        $this->storeRun(70, '2026-01-01 10:00', $this->fullSet());
        $this->storeRun(75, '2026-02-01 10:00', $this->fullSet());
        $this->storeRun(100, '2026-03-01 10:00', []);

        $this->artisan('bfsg:history', ['--url' => 'https://example.com', '--trend' => true])
            ->assertSuccessful()
            ->expectsTable(['Date', 'Score', 'Grade', 'Violations'], [
                ['2026-01-01 10:00', '70%', 'C', 1],
                ['2026-02-01 10:00', '75%', 'C', 1],
                ['2026-03-01 10:00', '100%', 'C', 1],
            ])
            ->expectsOutputToContain('Trend: improved by 30 points');
    }

    public function test_rows_stored_before_3_2_count_as_full_runs(): void
    {
        $this->storeRun(60, '2026-01-01 10:00', null);
        $this->storeRun(70, '2026-02-01 10:00', null);
        $this->storeRun(90, '2026-03-01 10:00', $this->fullSet());

        $this->artisan('bfsg:history', ['--url' => 'https://example.com', '--trend' => true])
            ->assertSuccessful()
            ->expectsTable(['Date', 'Score', 'Grade', 'Violations'], [
                ['2026-01-01 10:00', '60%', 'C', 1],
                ['2026-02-01 10:00', '70%', 'C', 1],
                ['2026-03-01 10:00', '90%', 'C', 1],
            ])
            ->expectsOutputToContain('Trend: improved by 30 points');
    }

    public function test_a_partial_run_after_old_rows_is_marked_and_not_compared_with_them(): void
    {
        $this->storeRun(60, '2026-01-01 10:00', null);
        $this->storeRun(60, '2026-02-01 10:00', null);
        $this->storeRun(100, '2026-03-01 10:00', ['headings']);

        $this->artisan('bfsg:history', ['--url' => 'https://example.com', '--trend' => true])
            ->assertSuccessful()
            ->expectsTable(['Date', 'Score', 'Grade', 'Violations', 'Analyzers'], [
                ['2026-01-01 10:00', '60%', 'C', 1, ''],
                ['2026-02-01 10:00', '60%', 'C', 1, ''],
                ['2026-03-01 10:00', '100%', 'C', 1, 'partial: headings'],
            ])
            ->doesntExpectOutputToContain('Trend');
    }

    public function test_trend_of_partial_runs_names_the_set(): void
    {
        $this->storeRun(60, '2026-01-01 10:00', null);
        $this->storeRun(50, '2026-02-01 10:00', ['headings']);
        $this->storeRun(80, '2026-03-01 10:00', ['headings']);

        $this->artisan('bfsg:history', ['--url' => 'https://example.com', '--trend' => true])
            ->assertSuccessful()
            ->expectsOutputToContain('Trend (headings): improved by 30 points');
    }

    public function test_trend_over_runs_without_analyzers_has_no_extra_column(): void
    {
        $this->storeRun(60, '2026-01-01 10:00', null);
        $this->storeRun(70, '2026-02-01 10:00', null);

        $this->artisan('bfsg:history', ['--url' => 'https://example.com', '--trend' => true])
            ->assertSuccessful()
            ->expectsTable(['Date', 'Score', 'Grade', 'Violations'], [
                ['2026-01-01 10:00', '60%', 'C', 1],
                ['2026-02-01 10:00', '70%', 'C', 1],
            ])
            ->expectsOutputToContain('Trend: improved by 10 points');
    }

    public function test_trend_requires_url(): void
    {
        $this->artisan('bfsg:history', ['--trend' => true])
            ->assertFailed();
    }

    public function test_cleanup_deletes_old_reports(): void
    {
        $oldReport = BfsgReport::create(['url' => 'https://example.com', 'total_violations' => 5, 'score' => 82, 'grade' => 'B']);
        BfsgReport::where('id', $oldReport->id)->update(['created_at' => now()->subDays(60)]);

        BfsgReport::create(['url' => 'https://example.com', 'total_violations' => 0, 'score' => 100, 'grade' => 'A+']);

        $this->artisan('bfsg:history', ['--cleanup' => true, '--days' => 30])
            ->assertSuccessful()
            ->expectsOutputToContain('Deleted 1');

        $this->assertCount(1, BfsgReport::all());
    }

    public function test_cleanup_with_url_deletes_only_that_urls_reports(): void
    {
        foreach (['https://a.example/x', 'https://b.example/y'] as $url) {
            $report = BfsgReport::create(['url' => $url, 'total_violations' => 1, 'score' => 95, 'grade' => 'B']);
            BfsgReport::where('id', $report->id)->update(['created_at' => now()->subDays(5)]);
        }

        $this->artisan('bfsg:history', ['--cleanup' => true, '--days' => '1', '--url' => 'https://a.example/x'])
            ->assertExitCode(0)
            ->expectsOutputToContain('https://a.example/x');

        $this->assertSame(['https://b.example/y'], BfsgReport::pluck('url')->all());
    }

    public function test_cleanup_with_trend_exits_2(): void
    {
        $report = BfsgReport::create(['url' => 'https://a.example/x', 'total_violations' => 1, 'score' => 95, 'grade' => 'B']);
        BfsgReport::where('id', $report->id)->update(['created_at' => now()->subDays(5)]);

        $this->artisan('bfsg:history', ['--cleanup' => true, '--trend' => true, '--days' => '1', '--url' => 'https://a.example/x'])
            ->assertExitCode(2);

        $this->assertCount(1, BfsgReport::all());
    }

    public function test_cleanup_nothing_to_delete(): void
    {
        $this->artisan('bfsg:history', ['--cleanup' => true])
            ->assertSuccessful()
            ->expectsOutputToContain('No old reports');
    }

    public function test_scores_are_printed_as_whole_numbers(): void
    {
        BfsgReport::create(['url' => 'https://example.com', 'total_violations' => 3, 'score' => 82.5, 'grade' => 'B'])
            ->forceFill(['created_at' => '2026-05-01 10:00'])->save();
        BfsgReport::create(['url' => 'https://example.com', 'total_violations' => 1, 'score' => 90.4, 'grade' => 'A'])
            ->forceFill(['created_at' => '2026-06-01 10:00'])->save();

        $this->artisan('bfsg:history', ['--url' => 'https://example.com', '--trend' => true])
            ->assertSuccessful()
            ->expectsTable(['Date', 'Score', 'Grade', 'Violations'], [
                ['2026-05-01 10:00', '83%', 'B', 3],
                ['2026-06-01 10:00', '90%', 'A', 1],
            ])
            ->expectsOutputToContain('Trend: improved by 7 points');
    }

    public function test_cleanup_reports_the_number_actually_deleted(): void
    {
        foreach ([90, 60, 45] as $days) {
            BfsgReport::create(['url' => 'https://example.com', 'total_violations' => 0, 'score' => 100, 'grade' => 'A+'])
                ->forceFill(['created_at' => now()->subDays($days)])->save();
        }

        $this->artisan('bfsg:history', ['--cleanup' => true, '--days' => 50])
            ->assertSuccessful()
            ->expectsOutputToContain('Deleted 2 reports older than 50 days.');

        $this->assertSame(1, BfsgReport::query()->count());
    }

    /** @return array<string, array{string}> */
    public static function invalidCounts(): array
    {
        return ['word' => ['thirty'], 'negative' => ['-5'], 'zero' => ['0'], 'decimal' => ['1.5']];
    }

    #[DataProvider('invalidCounts')]
    public function test_cleanup_rejects_invalid_days(string $days): void
    {
        foreach (range(1, 3) as $i) {
            BfsgReport::create(['url' => "https://example.com/{$i}", 'total_violations' => 1, 'score' => 90, 'grade' => 'A'])
                ->forceFill(['created_at' => now()->subHour()])->save();
        }

        $this->artisan('bfsg:history', ['--cleanup' => true, '--days' => $days])->assertExitCode(2);

        $this->assertSame(3, BfsgReport::count());
    }

    public function test_limit_must_be_a_positive_integer(): void
    {
        $this->artisan('bfsg:history', ['--limit' => 'abc'])->assertExitCode(2);
    }

    public function test_cleanup_with_an_overlong_days_value_exits_2_and_deletes_nothing(): void
    {
        BfsgReport::create(['url' => 'https://example.com/', 'total_violations' => 1, 'score' => 90, 'grade' => 'A'])
            ->forceFill(['created_at' => now()->subYears(5)])->save();

        $this->artisan('bfsg:history', ['--cleanup' => true, '--days' => '9999999999999999'])
            ->expectsOutputToContain('--days')
            ->assertExitCode(2);

        $this->assertSame(1, BfsgReport::count());
    }

    public function test_overlong_limit_exits_2(): void
    {
        $this->artisan('bfsg:history', ['--limit' => '9999999999999999'])->assertExitCode(2);
        $this->artisan('bfsg:history', ['--limit' => '1000000'])->assertExitCode(2);
    }

    public function test_options_up_to_six_digits_keep_working(): void
    {
        BfsgReport::create(['url' => 'https://example.com/', 'total_violations' => 1, 'score' => 90, 'grade' => 'A'])
            ->forceFill(['created_at' => now()->subYears(5)])->save();

        foreach (['365', '36500', '999999'] as $days) {
            $this->artisan('bfsg:history', ['--cleanup' => true, '--days' => $days])->assertExitCode(0);
        }

        foreach (['100', '100000', '999999'] as $limit) {
            $this->artisan('bfsg:history', ['--limit' => $limit])->assertExitCode(0);
        }
    }

    public function test_unknown_option_exits_2(): void
    {
        $this->artisan('bfsg:history', ['--bogus' => true])->assertExitCode(2);
    }

    public function test_stray_argument_exits_2(): void
    {
        $this->artisan('bfsg:history', ['stray' => 'value'])->assertExitCode(2);
    }

    public function test_valid_history_invocations_keep_their_exit_codes(): void
    {
        BfsgReport::create(['url' => 'https://example.com/', 'total_violations' => 1, 'score' => 90, 'grade' => 'A']);

        $this->artisan('bfsg:history')->assertExitCode(0);
        $this->artisan('bfsg:history', ['--trend' => true, '--url' => 'https://example.com/'])->assertExitCode(0);
        $this->artisan('bfsg:history', ['--cleanup' => true])->assertExitCode(0);
        $this->artisan('bfsg:history', ['--cleanup' => true, '--url' => 'https://example.com/'])->assertExitCode(0);
        $this->artisan('bfsg:history', ['--trend' => true])->assertExitCode(2);
    }

    public function test_missing_table_exits_2(): void
    {
        Schema::drop('bfsg_violations');
        Schema::drop('bfsg_reports');

        $this->artisan('bfsg:history')->assertExitCode(2);
    }

    public function test_a_database_error_shows_its_codes_without_sql_and_bindings(): void
    {
        // Migrated as far as the command can tell, but the queries fail
        DB::connection()->beforeExecuting(function (string $query, array $bindings) {
            if (str_contains($query, 'from "bfsg_reports"')) {
                $driver = new PDOException("SQLSTATE[42S02]: Base table or view not found: 1146 Table 's3cret.bfsg_reports' doesn't exist");
                $driver->errorInfo = ['42S02', 1146, "Table 's3cret.bfsg_reports' doesn't exist"];

                throw new QueryException('mysql', $query, $bindings, $driver);
            }
        });

        foreach ([true, false] as $debug) {
            config()->set('app.debug', $debug);

            foreach ([['--url' => 'https://example.com/s3cret'], ['--url' => 'https://example.com/s3cret', '--trend' => true], ['--cleanup' => true]] as $options) {
                $this->artisan('bfsg:history', $options)
                    ->expectsOutput('Database error: SQLSTATE[42S02], driver code 1146. Run php artisan migrate if the bfsg tables are missing or incomplete.')
                    ->assertExitCode(2);
            }
        }
    }

    public function test_urls_are_shown_without_credentials(): void
    {
        // Stored without them since 3.0; a row written by other code may still have some
        BfsgReport::create(['url' => 'https://example.com', 'total_violations' => 5, 'score' => 82, 'grade' => 'B']);
        BfsgReport::query()->toBase()->update(['url' => 'https://deploy:s3cret'.str_repeat('x', 40).'@example.com']);

        foreach ([
            [['--limit' => 5], 'https://example.com', 0],
            [['--url' => 'https://deploy:s3cret@other.test/x'], 'No reports found.', 0],
            [['--url' => 'https://deploy:s3cret@other.test/x', '--trend' => true], 'No reports found for: https://other.test/x', 0],
            [['--url' => 'https://deploy:s3cret@other.test/x', '--cleanup' => true], 'No old reports to clean up for https://other.test/x.', 0],
            [['--limit' => 'https://deploy:s3cret@other.test/x'], 'got: https://other.test/x', 2],
        ] as [$options, $expected, $exitCode]) {
            $output = new CapturedOutput;

            $this->assertSame($exitCode, Artisan::call('bfsg:history', $options, $output));
            $this->assertStringContainsString($expected, $output->stdout().$output->stderr());
            $this->assertStringNotContainsString('s3cret', $output->stdout().$output->stderr());
        }
    }

    public function test_url_filter_is_normalised(): void
    {
        config(['app.url' => 'http://localhost']);
        BfsgReport::create(['url' => 'http://localhost/contact', 'total_violations' => 1, 'score' => 90, 'grade' => 'A']);

        foreach (['/contact', 'HTTP://LOCALHOST/contact', 'http://localhost:80/contact'] as $url) {
            $this->artisan('bfsg:history', ['--url' => $url])->expectsOutputToContain('http://localhost/contact')->assertSuccessful();
        }

        $this->artisan('bfsg:history', ['--url' => 'http://localhost/contact/'])->expectsOutputToContain('No reports found')->assertSuccessful();
    }
}
