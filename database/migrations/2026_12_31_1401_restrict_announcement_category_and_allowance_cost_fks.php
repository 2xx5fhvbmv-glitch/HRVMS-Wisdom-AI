<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Module 15 C2: deleting an announcement category cascaded through every announcement (and its attachments and
 * congratulations). Module 16 H5: deleting a cost item cascaded through employees' allowances.
 * Both foreign keys become RESTRICT; the controllers refuse an in-use delete with a message.
 */
return new class extends Migration
{
    private array $fks = [
        // table, column, constraint, referenced table
        ['announcement', 'title', 'announcement_title_foreign', 'announcement_category'],
        ['employees_allowance', 'allowance_id', 'employees_allowance_allowance_id_foreign', 'resort_budget_costs'],
    ];

    public function up(): void
    {
        foreach ($this->fks as $fk) {
            $this->swap($fk, 'RESTRICT');
        }
    }

    public function down(): void
    {
        foreach ($this->fks as $fk) {
            $this->swap($fk, 'CASCADE');
        }
    }

    private function swap(array $fk, string $onDelete): void
    {
        [$table, $column, $name, $ref] = $fk;
        if (!Schema::hasTable($table) || !Schema::hasTable($ref) || !Schema::hasColumn($table, $column)) {
            return;
        }
        $exists = DB::selectOne(
            'SELECT 1 FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_NAME = ?',
            [$table, $name]
        );
        if ($exists) {
            DB::statement("ALTER TABLE `{$table}` DROP FOREIGN KEY `{$name}`");
        }
        DB::statement("ALTER TABLE `{$table}` ADD CONSTRAINT `{$name}` FOREIGN KEY (`{$column}`) REFERENCES `{$ref}` (`id`) ON DELETE {$onDelete}");
    }
};
