<?php

namespace Tests\Feature\Deploy;

use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

/**
 * GitHub refuses to start a workflow when a `run:` block that contains a ${{ }} expression is longer than 21,000
 * characters ("Exceeded max expression length"). CI never parses deploy.yml, so a long deploy script that grew an
 * expression only failed at the moment of a production deploy (2026-12-01). This keeps every workflow startable.
 */
class WorkflowLimitsTest extends TestCase
{
    public function test_no_run_block_with_an_expression_exceeds_githubs_limit(): void
    {
        $over = [];

        foreach (glob(base_path('.github/workflows/*.yml')) as $file) {
            $workflow = Yaml::parseFile($file);

            foreach ($workflow['jobs'] ?? [] as $job => $definition) {
                foreach ($definition['steps'] ?? [] as $step) {
                    $run = (string) ($step['run'] ?? '');

                    if (str_contains($run, '${{') && strlen($run) > 20000) {
                        $over[] = basename($file)." {$job} '".($step['name'] ?? '?')."': ".strlen($run).' chars';
                    }
                }
            }
        }

        $this->assertSame([], $over, 'move the step\'s ${{ }} values into its env: block');
    }
}
