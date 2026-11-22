<?php

declare(strict_types=1);

/*
 * Fails when line coverage in a Clover report is below a minimum.
 *
 * Usage: php bin/check-coverage.php build/clover.xml 95
 */

[$script, $report, $minimum] = $argv + [null, null, null];

if (!is_string($report) || !is_string($minimum) || !is_numeric($minimum)) {
    fwrite(STDERR, "Usage: php {$script} <clover.xml> <minimum percent>\n");
    exit(2);
}

$xml = @simplexml_load_file($report);
$metrics = $xml === false ? null : ($xml->project->metrics ?? null);
if ($metrics === null) {
    fwrite(STDERR, "Cannot read coverage metrics from {$report}.\n");
    exit(2);
}

$statements = (int) $metrics['statements'];
$covered = (int) $metrics['coveredstatements'];
$percent = $statements === 0 ? 0.0 : 100 * $covered / $statements;

printf("Line coverage: %.2f%% (%d/%d), minimum %.2f%%\n", $percent, $covered, $statements, (float) $minimum);

exit($percent + 1e-9 >= (float) $minimum ? 0 : 1);
