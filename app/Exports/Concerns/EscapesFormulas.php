<?php

namespace App\Exports\Concerns;

use Maatwebsite\Excel\DefaultValueBinder;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DataType;

/**
 * R11-D2 (CSV/Excel formula injection): use on an export together with `implements WithCustomValueBinder`. A text
 * value that starts with = + - @ tab or CR (a name, comment or answer someone typed) is written as plain text, so
 * Excel never runs it as a formula; real numbers like -5 are untouched. For a .csv download set $prefixFormulas
 * (Excel evaluates raw CSV text): the value then also gets a leading ' as OWASP recommends.
 * Not for a sheet that writes its own formulas (ExportEmployeeMainSheet's lookup columns).
 */
trait EscapesFormulas
{
    public bool $prefixFormulas = false;

    public function bindValue(Cell $cell, mixed $value): bool
    {
        if (\App\Helpers\Common::isSpreadsheetFormula($value)) {
            $cell->setValueExplicit($this->prefixFormulas ? "'" . $value : $value, DataType::TYPE_STRING);
            return true;
        }
        return (new DefaultValueBinder())->bindValue($cell, $value);
    }
}
