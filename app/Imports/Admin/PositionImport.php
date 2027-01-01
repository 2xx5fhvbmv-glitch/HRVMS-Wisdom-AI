<?php

namespace App\Imports\Admin;

use App\Models\Department;
use App\Models\Position;
use Maatwebsite\Excel\Concerns\ToCollection;
use Maatwebsite\Excel\Concerns\WithHeadingRow;
use Illuminate\Support\Collection;

class PositionImport implements ToCollection, WithHeadingRow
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
            $title   = trim((string) ($row['position_title'] ?? ''));
            $deptRaw = trim((string) ($row['department_name'] ?? ''));
            $code    = trim((string) ($row['code'] ?? ''));
            $short   = trim((string) ($row['short_title'] ?? ''));
            if ($title === '' && $deptRaw === '' && $code === '' && $short === '') { continue; }   // empty line
            // QA M3-L6: every column is required (code and short_title are NOT NULL) — a gap is reported, not dropped.
            $missing = array_keys(array_filter(['position_title' => $title, 'department_name' => $deptRaw, 'code' => $code, 'short_title' => $short], fn ($x) => $x === ''));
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

            if (Position::where('dept_id', $deptId)->where('position_title', $title)->exists()) {
                $this->skipped++;
                continue;
            }

            try {
                Position::create([
                    'dept_id'        => $deptId,
                    'position_title' => $title,
                    'code'           => $code,
                    'short_title'    => $short,
                    'status'         => 'active',
                ]);
                $this->created++;
            } catch (\Throwable $e) {
                \Log::warning("PositionImport row {$rowNum}: " . $e->getMessage());
                $this->errors[] = "Row {$rowNum}: could not be saved";
            }
        }
    }
}
