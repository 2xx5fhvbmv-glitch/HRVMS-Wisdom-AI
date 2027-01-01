<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * Every class import in app/ that the file actually uses must point at something that exists. A package swapped in an upgrade
 * (simplesoftwareio/simple-qrcode -> f9webltd/simple-qrcode) left two shopkeeper screens importing the old
 * namespace: PHP only fails when the line runs, so Add Payment / Add Product broke in production with no test failing.
 */
class ImportsResolveTest extends TestCase
{
    /** Checked 2026-12-07: comment/string matches, or code nothing calls. Remove an entry when its file is fixed or deleted. */
    private const KNOWN_DEAD = [
        'Console/Commands/weekly_plan_rollover_command.php: App\\Models\\Bccasing',      // command not scheduled
        'Console/Commands/weekly_plan_rollover_command.php: App\\Models\\BuffingPlan',
        'Helpers/Common.php: App\\Models\\User',                                         // only the word "User" in a comment
        'Http/Controllers/Auth/RegisterController.php: App\\User',                         // not routed
        'Http/Controllers/Resorts/TalentAcquisition/ApplicantsController.php: App\\Models\\ApplicantStatus', // SQL alias only
        'Models/Users.php: App\\Notifications\\AccountVerificationNotification',          // legacy model
        'Models/Users.php: App\\Notifications\\ReviewNotification',
        'Models/Users.php: App\\Notifications\\AccountDeactivateNotification',
        'Models/Users.php: App\\Notifications\\InvoiceNotification',
        'Notifications/ResetPasswordSuccessNotification.php: App\\Models\\Employees',     // "employee" branch: no caller passes it
        'Services/EmployeeAllowanceService.php: App\\Models\\ResortBenefitGridChild',     // service imported but never called
        'Services/RazorpayService.php: App\\Models\\Order',                               // legacy payment service
    ];

    public function test_every_class_import_in_app_exists()
    {
        $this->assertSame([], array_values(array_diff($this->missingImports(app_path()), self::KNOWN_DEAD)));
    }

    /** Verify-3 L15: a migration importing the removed QR package was fatal on a fresh migrate; routes load on every request. */
    public function test_every_class_import_in_migrations_seeders_and_routes_exists()
    {
        $this->assertSame([], array_merge(
            $this->missingImports(database_path('migrations')),
            $this->missingImports(database_path('seeders')),
            $this->missingImports(base_path('routes')),
        ));
    }

    private function missingImports(string $dir): array
    {
        $missing = [];
        foreach (File::allFiles($dir) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $code = File::get($file->getPathname());
            preg_match_all('/^use\s+([A-Za-z0-9_\\\\]+)(?:\s+as\s+(\w+))?\s*;/m', $code, $m, PREG_SET_ORDER);
            $body = preg_replace('/^use\s+[^;]+;/m', '', $code);
            foreach ($m as $u) {
                $class = $u[1];
                $short = ($u[2] ?? '') !== '' ? $u[2] : substr(strrchr('\\' . $class, '\\'), 1);
                if (!preg_match('/(?<![\w\\\\$])' . preg_quote($short, '/') . '\b/', $body)) {
                    continue;   // imported but never used: dead, harmless
                }
                if (!preg_match('/(?<![\w\\\\$])' . preg_quote($short, '/') . '\b(?!\\\\)/', $body)) {
                    continue;   // namespace import, only used as `Short\Class` (e.g. ExpressionLanguage\Node)
                }
                if (!class_exists($class) && !interface_exists($class) && !trait_exists($class) && !enum_exists($class)) {
                    $missing[] = $file->getRelativePathname() . ': ' . $class;
                }
            }
        }
        return $missing;
    }
}
