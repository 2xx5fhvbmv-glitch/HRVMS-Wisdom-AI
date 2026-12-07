<?php

namespace Tests\Feature;

use PHPUnit\Framework\TestCase;

/** Runs every tests/js/*.check.js with node, so the JS-only checks run with phpunit. Skipped where node is missing. */
class JsChecksTest extends TestCase
{
    public function test_every_js_check_script_passes(): void
    {
        exec('node --version 2>&1', $out, $code);
        if ($code !== 0) {
            $this->markTestSkipped('node is not installed');
        }
        $scripts = glob(__DIR__ . '/../js/*.check.js');
        $this->assertNotEmpty($scripts);
        foreach ($scripts as $script) {
            $output = [];
            exec('node ' . escapeshellarg($script) . ' 2>&1', $output, $code);
            $this->assertSame(0, $code, basename($script) . " failed:\n" . implode("\n", $output));
        }
    }
}
