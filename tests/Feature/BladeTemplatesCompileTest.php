<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/** view:cache does not syntax-check what it compiles: an unbalanced @if in a shared partial takes every page down. */
class BladeTemplatesCompileTest extends TestCase
{
    public function test_every_blade_template_compiles_to_valid_php()
    {
        $bad = [];
        foreach (File::allFiles(resource_path('views')) as $file) {
            if (!str_ends_with($file->getFilename(), '.blade.php')) {
                continue;
            }
            try {
                token_get_all(Blade::compileString(File::get($file->getPathname())), TOKEN_PARSE);
            } catch (\Throwable $e) {
                $bad[] = $file->getRelativePathname() . ': ' . $e->getMessage();
            }
        }
        $this->assertSame([], $bad);
    }
}
