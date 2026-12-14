<?php

namespace App\Exports;
use PhpOffice\PhpSpreadsheet\Cell\DataValidation;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Events\AfterSheet;
use Illuminate\Support\Enumerable;
use DB;
use Auth;
use Common;

class DeductionTemplateExport implements FromCollection, WithHeadings, WithEvents, \Maatwebsite\Excel\Concerns\WithCustomValueBinder
{
    use \App\Exports\Concerns\EscapesFormulas; // R11-D2

    public function headings(): array
    {
        return [
            'Deduction Name',
            'Deduction Type',
            'Currency',
            'Maximum Limit in (%)',
            'Maximum Limit Type'
        ];
    }

    public function collection(): Enumerable
    {
        // Map employees to date range with shift info
        $result = collect();

        $result->push([
            // 'emp_name' => '',
            'deduction_name' => '',
            'deduction_type' => '',
            'currency' => '',
            'maximum_limit' => '',
            'maximum_limit_type' => ''
        ]);
            
        return $result;
    }


    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function(AfterSheet $event) {
                $sheet = $event->sheet->getDelegate();
                // Create dropdown validation for column C (Currency)
                $currency = ['USD', 'Rufiyaa'];
                if (!empty($currency)) {
                    $highestRow = $sheet->getHighestRow();
                    // dd($highestRow);
                    // Create dropdown validation for column C (Status)
                    $validation = tap(new \PhpOffice\PhpSpreadsheet\Cell\DataValidation, fn ($v) => $sheet->setDataValidation('C2:C200', $v));
                    $validation->setType(DataValidation::TYPE_LIST)
                        ->setErrorStyle(DataValidation::STYLE_STOP)
                        ->setAllowBlank(true)
                        ->setShowInputMessage(true)
                        ->setShowErrorMessage(true)
                        ->setShowDropDown(true)
                        ->setErrorTitle('Input Error')
                        ->setError('Select a currency from the list')
                        ->setPromptTitle('Status currency')
                        ->setPrompt('Choose a currency from the dropdown')
                        ->setFormula1('"' . implode(',', $currency) . '"');
                }

                // Create dropdown validation for column E (Maximum Limit Type)
                $limitTypes = ['percentage', 'fixed'];
                $typeValidation = tap(new \PhpOffice\PhpSpreadsheet\Cell\DataValidation, fn ($v) => $sheet->setDataValidation('E2:E200', $v));
                $typeValidation->setType(DataValidation::TYPE_LIST)
                    ->setErrorStyle(DataValidation::STYLE_STOP)
                    ->setAllowBlank(true)
                    ->setShowInputMessage(true)
                    ->setShowErrorMessage(true)
                    ->setShowDropDown(true)
                    ->setErrorTitle('Input Error')
                    ->setError('Select a limit type from the list')
                    ->setPromptTitle('Limit Type')
                    ->setPrompt('Choose percentage or fixed')
                    ->setFormula1('"' . implode(',', $limitTypes) . '"');
            }
        ];
    }
}
