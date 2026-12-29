<?php

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Keeps the layers honest. Dependencies point inwards:
 *
 *   Http, Console  ->  Application  ->  Domain  ->  Models
 *                           |                         |
 *                           v                         v
 *                     Infrastructure          (Persistence only)
 *
 * Models (app/Models) are Eloquent models, so the one door they may open to
 * Infrastructure is Persistence (for example MongoDB id sequences).
 */
class ArchitectureTest extends TestCase
{
    /** @return array<string, array{0: string, 1: array<int, string>}> */
    public static function layers(): array
    {
        return [
            'Models' => ['Models', ['App\\Application', 'App\\Http', 'App\\Console', 'App\\Infrastructure\\Search', 'App\\Infrastructure\\Messaging', 'App\\Infrastructure\\Observability', 'App\\Infrastructure\\Resilience']],
            'Domain' => ['Domain', ['App\\Application', 'App\\Http', 'App\\Console', 'App\\Infrastructure\\Search', 'App\\Infrastructure\\Messaging', 'App\\Infrastructure\\Observability', 'App\\Infrastructure\\Resilience']],
            'Application' => ['Application', ['App\\Http', 'App\\Console']],
            'Infrastructure' => ['Infrastructure', ['App\\Application', 'App\\Http', 'App\\Console']],
        ];
    }

    /** @param  array<int, string>  $forbidden */
    #[DataProvider('layers')]
    public function test_layer_does_not_depend_on_outer_layers(string $layer, array $forbidden): void
    {
        $violations = [];

        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 2).'/app/'.$layer));
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            preg_match_all('/\\\\?(App\\\\[A-Za-z0-9_\\\\]+)/', (string) file_get_contents($file->getPathname()), $matches);
            foreach (array_unique($matches[1]) as $class) {
                foreach ($forbidden as $prefix) {
                    if (str_starts_with($class, $prefix.'\\')) {
                        $violations[] = basename($file->getPathname())." uses {$class}";
                    }
                }
            }
        }

        $this->assertSame([], $violations, "{$layer} must not depend on: ".implode(', ', $forbidden));
    }
}
