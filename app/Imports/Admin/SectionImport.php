<?php

namespace App\Imports\Admin;

use App\Models\Department;
use App\Models\Section;
use Maatwebsite\Excel\Concerns\ToCollection;
use Maatwebsite\Excel\Concerns\WithHeadingRow;
use Illuminate\Support\Collection;

class SectionImport implements ToCollection, WithHeadingRow
{
    public int $created = 0;
    public int $skipped = 0;
    public array $errors = [];

    public function collection(Collection $rows): void
    {
        // QA M3-L6: a department name shared by two departments is ambiguous — refused, never guessed.
        $deptIndex = Department::get(['id', 'name'])->groupBy(fn ($d) => strtolower(trim($d->name)))->map(fn ($g) => $g->pluck('id')->all());

        foreach ($rows as $i => $row) {
            $rowNum = $i + 2;
            $name    = trim((string) ($row['name'] ?? ''));
            $deptRaw = trim((string) ($row['department_name'] ?? ''));
            $code    = trim((string) ($row['code'] ?? ''));
            $short   = trim((string) ($row['short_name'] ?? ''));
            if ($name === '' && $deptRaw === '' && $code === '' && $short === '') { continue; }   // empty line
            // QA M3-L6: every column is required (code and short_name are NOT NULL) — a gap is reported, not dropped.
            $missing = array_keys(array_filter(['name' => $name, 'department_name' => $deptRaw, 'code' => $code, 'short_name' => $short], fn ($x) => $x === ''));
            if ($missing) {
                $this->errors[] = "Row {$rowNum}: " . implode(', ', $missing) . ' missing';
                continue;
            }

            $deptIds = $deptIndex[strtolower($deptRaw)] ?? [];
            if (!$deptIds) {
                $this->errors[] = "Row {$rowNum}: department \"{$deptRaw}\" not found";
                continue;
            }
            if (count($deptIds) > 1) {
                $this->errors[] = "Row {$rowNum}: more than one department is named \"{$deptRaw}\" — rename one first";
                continue;
            }
            $deptId = $deptIds[0];

            if (Section::where('dept_id', $deptId)->where('name', $name)->exists()) {
                $this->skipped++;
                continue;
            }

            try {
                Section::create([
                    'dept_id'    => $deptId,
                    'name'       => $name,
                    'code'       => $code,
                    'short_name' => $short,
                    'status'     => 'active',
                ]);
                $this->created++;
            } catch (\Throwable $e) {
                \Log::warning("SectionImport row {$rowNum}: " . $e->getMessage());
                $this->errors[] = "Row {$rowNum}: could not be saved";
            }
        }
    }
}
