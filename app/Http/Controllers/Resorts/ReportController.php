<?php
namespace App\Http\Controllers\Resorts;
use DB;
use Auth;
use Schema;
use Carbon\Carbon;
use App\Models\Resort;
use Illuminate\Http\Request;
use App\Models\ResortReports;
use App\Helpers\Common;
use App\Exports\ReportExport;
use Barryvdh\DomPDF\Facade\Pdf;
use App\Http\Controllers\Controller;
use Maatwebsite\Excel\Facades\Excel;
class ReportController extends Controller
{
    // Reports rule 7 / QA M4: downloads allow up to 50,000 rows (the screen shows 1,000: ReportFilterData).
    const EXPORT_LIMIT = 50000;

    public function __construct()
    {
        $this->resort = Auth::guard('resort-admin')->user();
        if(!$this->resort) return;
    }
    public function index(Request $request)
    {

        $r = $this->resort;
        if($request->ajax())
        {
            $dateFormat = Common::getDateFormateFromSettings();
            // R-01: hide saved reports the current user can no longer run
            // (their role/department changed, or a colleague built it
            // against a module — e.g. Payroll — they don't have access to).
            // Legacy reports with no resolvable module/entity are left
            // visible as before; runReport() already returns empty data
            // for those.
            // Reports rule 5 / QA M2: saved reports are private to the person who made them.
            $reports = $this->ownReports()->orderBy("created_at","desc")->get()
                ->filter(function ($report) {
                    $params = $report->query_params ?? [];
                    $def = $this->findEntityDef($params['module'] ?? null, $params['entity'] ?? null);
                    return !$def || $this->canAccessEntity($def);
                })->values();

            return datatables()->of($reports)
            ->addColumn('action', function ($row)
            {
                $viewRoute = route('reports.show', base64_encode($row->id));
                $editRoute = route('reports.edit', base64_encode($row->id));
                return '<a target="_blank" href="'. $viewRoute .'" class="btn eb-btn-secondary btn-sm me-1" title="View"><i class="fa fa-eye"></i></a>'
                    . '<a href="'. $editRoute .'" class="btn eb-btn-secondary btn-sm me-1" title="Edit"><i class="fa fa-pen"></i></a>'
                    . '<button type="button" class="btn eb-btn-critical btn-sm report-delete-btn" data-id="'. $row->id .'" title="Delete"><i class="fa fa-trash"></i></button>';
            })
            ->editColumn('name', function ($row) 
            {
                return  $row->name;
            })
            ->editColumn('CareatedAt', function ($row) use ($dateFormat)
            {
                return  $row->created_at->format($dateFormat);
            })
            ->editColumn('description', function ($row) 
            {
                return  $row->description;
            })
            // R-03: name/description are free text set at report creation
            // (ReportController::store()) — printing them raw was a stored
            // XSS (anyone who could create a report could inject a
            // <script> that ran for every later viewer of this list).
            // 'action' is the only column that's genuinely built HTML.
            ->rawColumns(['action'])
            ->make(true);
        }
        $page_title = 'Reports';
        return view('resorts.reports.index', compact('page_title'));
    }
    public function create()
    {
         if(Common::checkRouteWisePermission('resort.report.index',config('settings.resort_permissions.create')) == false){
            return abort(403, 'Unauthorized access');
         }
         $page_title = 'Custom Report';
        // HR picks by Module -> Entity -> curated business Fields. They never see
        // raw table or column names; the catalog below is the only vocabulary.
        $catalog = $this->reportFieldCatalog();
        return view('resorts.reports.create', compact('catalog', 'page_title'));
    }

    /**
     * The curated semantic catalog the UI renders, filtered to entities whose
     * base table actually exists. Shape for the front end:
     *   [ Module => [ Entity => [ 'table' => t, 'fields' => [ 'Label', ... ] ] ] ]
     * Only field labels are exposed — never columns, joins or related tables.
     */
    private function reportFieldCatalog(): array
    {
        $catalog = [];
        foreach ((array) config('report_fields', []) as $module => $entities) {
            foreach ((array) $entities as $entity => $def) {
                $table = $def['table'] ?? null;
                if (!$table || !Schema::hasTable($table)) {
                    continue;
                }
                // R-01: don't offer a module/entity in the picker the caller
                // can't actually run a report against — store() would reject
                // it anyway, but showing it first just invites a 403.
                if (!$this->canAccessEntity($def)) {
                    continue;
                }
                $catalog[$module][$entity] = [
                    'table'  => $table,
                    // R11-D1: salary / passport & personal columns only for the people allowed to see them.
                    'fields' => array_keys(array_filter($def['fields'] ?? [], fn ($fd) => Common::mayViewReportField($fd))),
                ];
            }
        }
        return $catalog;
    }

    /**
     * Resolve a single Module/Entity to its raw definition from config, or null.
     * This is the gatekeeper: anything the builder runs must come from here.
     */
    private function findEntityDef(?string $module, ?string $entity): ?array
    {
        $def = config("report_fields.$module.$entity");
        if (!is_array($def) || empty($def['table']) || !Schema::hasTable($def['table'])) {
            return null;
        }
        return $def;
    }

    /**
     * R-01: the builder let anyone holding the single generic "Reports"
     * permission pick ANY module as a data source — including Payroll
     * (bank accounts/salaries) and Visa — regardless of whether they have
     * access to that module itself (e.g. an L&D manager, who
     * Common::hasFullDataAccess() legitimately admits for general
     * reporting, could still pick "Payroll" and read every salary).
     * Driven by the 'access' tag on the entity's config/report_fields.php
     * definition, resolved via Common::canRunReport() — which reuses each
     * module's own already-decided access rule (payroll, visa, budget,
     * grievance/disciplinary/incident) and falls back to the general
     * HR/GM/master-admin baseline for everything else.
     *
     * Returns null (whole resort), an array of allowed department ids, or
     * false (no access at all) — see Common::canRunReport().
     */
    private function reportAccessScope(array $def)
    {
        return Common::canRunReport($def['access'] ?? 'general');
    }

    private function canAccessEntity(array $def): bool
    {
        $scope = $this->reportAccessScope($def);
        if ($scope === false) {
            return false;
        }
        // Reports rule 2 / QA M1: a department-scoped viewer only gets sources that can be narrowed to
        // their department; the rest (Applicants, Learning Programs, Surveys...) are not offered.
        return !is_array($scope) || $this->deptPath($def) !== null;
    }

    /**
     * QA M1: how a source reaches the department — its own column ('col'), or through the employee
     * the row belongs to ('employee', employee_fk). Null when there is no department link at all.
     */
    private function deptPath(array $def): ?array
    {
        $table = $def['table'];
        if (!empty($def['dept_col'])) {
            return ['col', $def['dept_col']];
        }
        if (Schema::hasColumn($table, 'Dept_id')) {
            return ['col', 'Dept_id'];
        }
        if (Schema::hasColumn($table, 'department_id')) {
            return ['col', 'department_id'];
        }
        if (!empty($def['employee_fk'])) {
            return ['employee', $def['employee_fk']];
        }
        return null;
    }

    /** Reports rule 5 / QA M2: this organization's reports saved by the signed-in person only. */
    private function ownReports()
    {
        return ResortReports::where('resort_id', $this->resort->resort_id)->where('created_by', $this->resort->id);
    }

    /**
     * R-01 item 3: explicit 403 for run/export/insights when the caller no
     * longer has access to the module a saved report was built against.
     * runReport() also refuses defensively (returns empty data) for the
     * same case, but this makes the failure visible instead of silently
     * blank. Legacy reports with no resolvable module/entity are left
     * alone (same as index()'s listing filter).
     */
    private function assertReportAccessible(ResortReports $report): void
    {
        $params = $report->query_params ?? [];
        $def = $this->findEntityDef($params['module'] ?? null, $params['entity'] ?? null);
        if ($def && !$this->canAccessEntity($def)) {
            abort(403, 'You do not have access to that module.');
        }
    }

    /** QA M2: the edit form saves back into the same report. */
    public function update(Request $request, $id)
    {
        if (Common::checkRouteWisePermission('resort.report.index', config('settings.resort_permissions.edit')) == false) {
            return response()->json(['success' => false, 'message' => 'Unauthorized access'], 403);
        }
        $existing = $this->ownReports()->find(is_numeric($id) ? (int) $id : base64_decode($id));
        if (!$existing) {
            return response()->json(['success' => false, 'message' => 'Report not found'], 404);
        }
        return $this->store($request, $existing);
    }

    public function store(Request $request, ?ResortReports $existing = null)
    {
        // R-01 item 5: this only ever ran behind the middleware's blanket
        // 'view' permission check — anyone who could see the Reports page
        // could save a new report, regardless of whether they hold the
        // "create" level for it (same gap edit()/destroy() had).
        if (!$existing && Common::checkRouteWisePermission('resort.report.index', config('settings.resort_permissions.create')) == false) {
            return response()->json(['success' => false, 'message' => 'Unauthorized access'], 403);
        }

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
            'module' => 'required|string',
            'entity' => 'required|string',
            'fields' => 'required|array|min:1',
            'filters' => 'nullable|array',
            'from_date' => 'nullable|date_format:Y-m-d',
            'to_date' => 'nullable|date_format:Y-m-d',
        ]);

        // Reject anything not exposed through the curated semantic catalog.
        $def = $this->findEntityDef($validated['module'], $validated['entity']);
        if (!$def) {
            return response()->json(['success' => false, 'message' => 'That data source is not available for reporting.'], 422);
        }

        // R-01: don't let a report be created against a module the caller
        // doesn't actually have access to.
        if (!$this->canAccessEntity($def)) {
            return response()->json(['success' => false, 'message' => 'You do not have access to that module.'], 403);
        }

        // Keep only fields that exist in this entity, preserving the catalog order
        // so report columns are always laid out consistently.
        $allowedFields = array_keys($def['fields']);
        $selectedFields = array_values(array_intersect($allowedFields, $validated['fields']));
        if (empty($selectedFields)) {
            return response()->json(['success' => false, 'message' => 'Please choose at least one valid field.'], 422);
        }

        // Filters may only reference fields the report actually includes.
        $filters = [];
        foreach ($validated['filters'] ?? [] as $filter) {
            if (!empty($filter['field']) && in_array($filter['field'], $selectedFields, true)
                && isset($filter['operator'], $filter['value']) && $filter['value'] !== '') {
                $filters[] = [
                    'field'    => $filter['field'],
                    'operator' => $filter['operator'],
                    'value'    => $filter['value'],
                ];
            }
        }

        $query_params = [
            'module'  => $validated['module'],
            'entity'  => $validated['entity'],
            'table'   => $def['table'],
            'fields'  => $selectedFields,
            'filters' => $filters,
        ];
        // QA M2: Edit changes the same report (reports.update passes its id); never a copy.
        $report               =  $existing ?? new ResortReports();
        $report->name         = $validated['name'];
        // QA L3: description and dates are optional.
        $report->description  = $validated['description'] ?? null;
        $report->from_date    = $validated['from_date'] ?? null;
        $report->to_date      = $validated['to_date'] ?? null;
        $report->query_params =  $query_params;
        $report->resort_id    = $this->resort->resort_id;
        $report->created_by   = $report->created_by ?? $this->resort->id;
        $report->save();
        return response()->json([
            'success' => true,
            'message' => $existing ? 'Report updated successfully' : 'Report created successfully',
            'redirect_url' => route('resort.report.index')
        ]);
    }
    public function show($id, Request $request)
    {
        if(Common::checkRouteWisePermission('resort.report.index',config('settings.resort_permissions.view')) == false){
            return abort(403, 'Unauthorized access');
        }
    
        $page_title = 'Report Details';
        $report = $this->ownReports()->findOrFail(base64_decode($id));
        $this->assertReportAccessible($report);
        $form_date =  $report->from_date ? Carbon::parse($report->from_date)->format('d/m/Y') : '';
        $to_date =  $report->to_date ? Carbon::parse($report->to_date)->format('d/m/Y') : '';
        return view('resorts.reports.show',compact('report','form_date','to_date','page_title'));
    }
    public function FetchReportData(Request $request)
    {

        $report = $this->ownReports()->findOrFail($request->report_id);
        $this->assertReportAccessible($report);
        // QA L2: from, then to (the arguments were passed swapped).
        $result  = $this->runReport($request->report_id, $request->formdate, $request->todate);
        $columns = $result['columns'];
        $data    = $result['rows'];
        $total   = !empty($result['too_many']) ? $result['total'] : count($data);
        $notice  = ($result['too_many'] ?? false)
            ? 'This report has ' . number_format($total) . ' rows, more than can be shown. Narrow the dates or filters.'
            : null;

        // Rule 7 / QA M4: the view shows the first 1,000 rows and says how many there are.
        $html =  view('resorts.renderfiles.ReportFilterData', compact('report', 'columns', 'data', 'notice'))->render();

        return response()->json([
            'html' => $html,
            "columns" => $notice ? 0 : count($data), // too many rows: export stays disabled
            'total' => $total,
        ]);
    }
    /**
     * Run a saved report and return resolved, display-ready data.
     * Shape: [ 'columns' => [ 'Field Label', ... ], 'rows' => [ [ 'Field Label' => value ], ... ] ].
     *
     * Everything is driven by the curated config/report_fields definition, so a
     * report can only ever read tables/columns that were deliberately exposed.
     * Business labels are resolved here (names from related tables, rank/grade
     * mappings, date formatting) — the views just print label => value.
     */
    private function runReport($id, $fromDate, $toDate): array
    {
        $report = $this->ownReports()->where('id', $id)->first();
        $params = $report->query_params ?? [];
        // QA L2: the saved range is the default when the page sends none.
        $fromDate = $fromDate ?: ($report->from_date ?? null);
        $toDate   = $toDate ?: ($report->to_date ?? null);

        $def = $this->findEntityDef($params['module'] ?? null, $params['entity'] ?? null);
        // Legacy reports (old column-based query_params) have no entity definition.
        if (!$def) {
            return ['columns' => [], 'rows' => []];
        }

        // R-01: a report saved against a module the caller (still) doesn't
        // have access to — e.g. someone else on the resort created it, or
        // the caller's role/department changed since — returns nothing
        // rather than the underlying module's data. Single choke point:
        // every data-returning caller (FetchReportData/export/AiInsideReport)
        // goes through runReport(). $scope is null (whole resort), an array
        // of allowed department ids, or false (no access) — see
        // Common::canRunReport().
        $scope = $this->reportAccessScope($def);
        if ($scope === false) {
            return ['columns' => [], 'rows' => []];
        }

        $table       = $def['table'];
        $employeeFk  = $def['employee_fk'] ?? null;
        $fieldDefs   = $def['fields'];
        // Honour the saved field order, but only for fields still in the catalog.
        // R11-D1: a restricted (salary / personal) column is dropped for a viewer without that right — this is
        // the single choke point for on-screen, export (xlsx/csv/pdf) and AI-insights data.
        $labels = array_values(array_filter(
            $params['fields'] ?? [],
            fn ($label) => isset($fieldDefs[$label]) && Common::mayViewReportField($fieldDefs[$label])
        ));
        $filters = $params['filters'] ?? [];

        // ---- Base query: resort + department scoping + created_at date range ----
        $query = DB::table($table);
        if (Schema::hasColumn($table, 'deleted_at')) {
            $query->whereNull("$table.deleted_at"); // audit run-5 P19: soft-deleted rows stay out of reports
        }
        $resortId = $this->resort->resort_id;
        if (Schema::hasColumn($table, 'resort_id')) {
            $query->where("$table.resort_id", $resortId);
        } elseif (!empty($def['resort_via'])) {
            // QA C1: a child table without resort_id (payroll_reviews) is bound to its resort-filtered parent.
            $via = $def['resort_via'];
            $query->whereIn("$table.{$via['fk']}", fn ($q) => $q->select('id')->from($via['table'])->where('resort_id', $resortId));
        } else {
            // QA C1: never run a source unfiltered — no resort column and no declared parent means no rows.
            \Log::error('Custom report source has no resort binding', ['table' => $table]);
            return ['columns' => $labels, 'rows' => []];
        }

        foreach ($def['where'] ?? [] as $col => $value) {
            $query->where("$table.$col", $value);   // fixed condition of the source, e.g. approved disciplinary cases only
        }

        if (is_array($scope)) {
            // R-01 item 4 / QA M1: by the source's own department column, else through the row's employee;
            // a source with neither returns nothing (and is not offered to this viewer, canAccessEntity()).
            $path = $this->deptPath($def);
            if (!$path) {
                return ['columns' => $labels, 'rows' => []];
            }
            if ($path[0] === 'col') {
                $query->whereIn("$table.{$path[1]}", $scope);
            } else {
                $query->whereIn("$table.{$path[1]}", fn ($q) => $q->select('id')->from('employees')
                    ->where('resort_id', $resortId)->whereIn('Dept_id', $scope));
            }
        }

        // Be resilient about both formats (d/m/Y and already-normalised Y-m-d)
        $parseFlexible = function ($value, $endOfDay = false) {
            if (empty($value)) return null;
            foreach (['d/m/Y', 'Y-m-d', 'd-m-Y'] as $fmt) {
                try {
                    $c = Carbon::createFromFormat($fmt, $value);
                    return $endOfDay ? $c->endOfDay() : $c->startOfDay();
                } catch (\Exception) {}
            }
            try {
                $c = Carbon::parse($value);
                return $endOfDay ? $c->endOfDay() : $c->startOfDay();
            } catch (\Exception) {}
            return null;
        };
        $from = $parseFlexible($fromDate, false);
        $to   = $parseFlexible($toDate, true);
        if (Schema::hasColumn($table, 'created_at')) {
            if ($from && $to && $from->greaterThan($to)) { [$from, $to] = [$to->copy()->startOfDay(), $from->copy()->endOfDay()]; }
            // QA L2: one date alone is an open-ended range.
            if ($from) { $query->where("$table.created_at", '>=', $from->format('Y-m-d H:i:s')); }
            if ($to)   { $query->where("$table.created_at", '<=', $to->format('Y-m-d H:i:s')); }
        }

        // Rule 7 / QA M4: count first; above the download cap nothing is loaded.
        $total = (clone $query)->count();
        if ($total > self::EXPORT_LIMIT) {
            return ['columns' => $labels, 'rows' => [], 'total' => $total, 'too_many' => true];
        }

        $baseRows = $query->get()->map(fn ($r) => (array) $r)->all();
        if (empty($baseRows)) {
            return ['columns' => $labels, 'rows' => []];
        }

        // ---- Batch-load everything the selected fields need (no N+1) ----
        $selectedDefs = array_intersect_key($fieldDefs, array_flip($labels));

        $needsEmployee = false;
        foreach ($selectedDefs as $fd) {
            if (isset($fd['employee_col']) || isset($fd['employee_name']) || isset($fd['employee_lookup'])) {
                $needsEmployee = true;
                break;
            }
        }

        // Map of employees keyed by employees.id. For the Employees entity the
        // base row IS the employee, so no extra fetch is needed.
        $employees = [];
        if ($needsEmployee && $employeeFk) {
            $empIds = array_filter(array_unique(array_column($baseRows, $employeeFk)));
            if (!empty($empIds)) {
                // QA C1: only this organization's employees, whatever ids the source holds.
                $employees = DB::table('employees')->where('resort_id', $resortId)->whereIn('id', $empIds)
                    ->get()->keyBy('id')->map(fn ($r) => (array) $r)->all();
            }
        }
        $employeeFor = function (array $baseRow) use ($employeeFk, $employees) {
            if (!$employeeFk) return $baseRow;           // base row is the employee
            $fk = $baseRow[$employeeFk] ?? null;
            return $fk !== null ? ($employees[$fk] ?? null) : null;
        };

        // Lookup tables keyed by id. We union every id needed for a given table.
        $lookupMaps = [];
        $collectLookup = function ($table, $id) use (&$lookupMaps) {
            if ($table && $id !== null && $id !== '') {
                $lookupMaps[$table][$id] = true;
            }
        };
        $needAdmin = false;
        foreach ($baseRows as $baseRow) {
            $emp = $employeeFor($baseRow);
            foreach ($selectedDefs as $fd) {
                if (isset($fd['lookup'])) {
                    $collectLookup($fd['lookup'], $baseRow[$fd['fk']] ?? null);
                } elseif (isset($fd['employee_lookup']) && $emp) {
                    $collectLookup($fd['employee_lookup'], $emp[$fd['fk']] ?? null);
                } elseif (isset($fd['employee_name'])) {
                    $needAdmin = true;
                    if ($emp) { $collectLookup('resort_admins', $emp['Admin_Parent_id'] ?? null); }
                }
            }
        }
        foreach ($lookupMaps as $lt => $idSet) {
            $rows = DB::table($lt)->whereIn('id', array_keys($idSet))
                ->get()->keyBy('id')->map(fn ($r) => (array) $r)->all();
            $lookupMaps[$lt] = $rows;
        }

        // ---- Resolve each base row into a label => display-value array ----
        $eligibility = config('settings.eligibilty', []);
        $dateFormat  = Common::getDateFormateFromSettings();
        $format = function ($fd, array $baseRow) use ($employeeFor, $lookupMaps, $eligibility, $dateFormat) {
            if (isset($fd['employee_name'])) {
                $emp = $employeeFor($baseRow);
                $admin = $emp ? ($lookupMaps['resort_admins'][$emp['Admin_Parent_id'] ?? null] ?? null) : null;
                if (!$admin) return 'N/A';
                $name = trim(($admin['first_name'] ?? '') . ' ' . ($admin['last_name'] ?? ''));
                return $name !== '' ? $name : 'N/A';
            }
            if (isset($fd['lookup'])) {
                $rec = $lookupMaps[$fd['lookup']][$baseRow[$fd['fk']] ?? null] ?? null;
                $v = $rec[$fd['name']] ?? null;
                return ($v === null || $v === '') ? 'N/A' : $v;
            }
            if (isset($fd['employee_lookup'])) {
                $emp = $employeeFor($baseRow);
                $rec = $emp ? ($lookupMaps[$fd['employee_lookup']][$emp[$fd['fk']] ?? null] ?? null) : null;
                $v = $rec[$fd['name']] ?? null;
                return ($v === null || $v === '') ? 'N/A' : $v;
            }

            // Plain / employee column with optional cast.
            if (isset($fd['employee_col'])) {
                $srcRow = $employeeFor($baseRow);
                $v = $srcRow[$fd['employee_col']] ?? null;
            } else {
                $srcRow = $baseRow;
                $v = $baseRow[$fd['col']] ?? null;
            }
            if ($v === null || $v === '') return 'N/A';

            $cast = $fd['cast'] ?? null;
            if ($cast === 'eligibility') {
                return $eligibility[$v] ?? $v;
            }
            if ($cast === 'date') {
                try { return Carbon::parse($v)->format($dateFormat); } catch (\Exception) { return $v; }
            }
            if ($cast === 'money') {
                if (!is_numeric($v)) { return $v; }
                // Salaries can be held in USD or MVR per employee — convert
                // via the shared helper (same as every other money report)
                // instead of appending the raw currency code as text.
                $currency = isset($fd['currency_col']) ? ($srcRow[$fd['currency_col']] ?? 'USD') : 'USD';
                return Common::formatCurrency((float) $v, $currency);
            }
            return $v;
        };

        // QA H1: greater_than / less_than compare the raw value (a number in the display currency, or a
        // date) — never the formatted text ("$ 600.00" was 0 and "12/03/2021" was 12).
        $comparable = function ($fd, array $baseRow) use ($employeeFor, $parseFlexible) {
            if (isset($fd['employee_col'])) {
                $srcRow = $employeeFor($baseRow) ?? [];
                $v = $srcRow[$fd['employee_col']] ?? null;
            } elseif (isset($fd['col'])) {
                $srcRow = $baseRow;
                $v = $baseRow[$fd['col']] ?? null;
            } else {
                return null;
            }
            if ($v === null || $v === '') return null;
            $cast = $fd['cast'] ?? null;
            if ($cast === 'date') {
                $d = $parseFlexible(substr((string) $v, 0, 10));
                return $d ? $d->timestamp : null;
            }
            if (!is_numeric($v)) return null;
            if ($cast === 'money') {
                $currency = isset($fd['currency_col']) ? ($srcRow[$fd['currency_col']] ?? 'USD') : 'USD';
                return (float) Common::convertToDisplayCurrency((float) $v, $currency);
            }
            return (float) $v;
        };

        $rows = [];
        foreach ($baseRows as $baseRow) {
            $out = [];
            $raw = [];
            foreach ($labels as $label) {
                $out[$label] = $format($selectedDefs[$label], $baseRow);
                $raw[$label] = $comparable($selectedDefs[$label], $baseRow);
            }
            if (!empty($filters) && !$this->rowMatchesFilters($out, $raw, $filters, $selectedDefs, $parseFlexible)) {
                continue;
            }
            $rows[] = $out;
        }

        return ['columns' => $labels, 'rows' => $rows];
    }

    /** QA H1: text operators on the displayed text, comparisons on the raw number / date. */
    private function rowMatchesFilters(array $row, array $raw, array $filters, array $defs, callable $parseFlexible): bool
    {
        foreach ($filters as $filter) {
            $field = $filter['field'] ?? null;
            if ($field === null || !array_key_exists($field, $row)) { return false; }
            $cell  = (string) $row[$field];
            $value = (string) $filter['value'];
            $op    = $filter['operator'] ?? '';
            if ($op === 'equals' && strcasecmp($cell, $value) !== 0) return false;
            if ($op === 'contains' && stripos($cell, $value) === false) return false;
            if ($op === 'greater_than' || $op === 'less_than') {
                $left = $raw[$field] ?? null;
                if (($defs[$field]['cast'] ?? null) === 'date') {
                    $d = $parseFlexible($value);
                    $right = $d ? $d->timestamp : null;
                } else {
                    $clean = preg_replace('/[^0-9.\-]/', '', $value);
                    $right = is_numeric($clean) ? (float) $clean : null;
                }
                if ($left === null || $right === null) return false;
                if ($op === 'greater_than' && !($left > $right)) return false;
                if ($op === 'less_than' && !($left < $right)) return false;
            }
        }
        return true;
    }
    public function export(Request $request)
    {
        
        $report = $this->ownReports()->findOrFail(base64_decode($request->report_id));
        $this->assertReportAccessible($report);
        // QA L2: from, then to.
        $result = $this->runReport(base64_decode($request->report_id), $request->Form_formdate, $request->Form_todate);
        if ($result['too_many'] ?? false) {
            abort(422, 'This report has ' . number_format($result['total']) . ' rows; downloads allow up to ' . number_format(self::EXPORT_LIMIT) . '. Narrow the dates or filters.');
        }
        // Reports rule 8 / QA M5: every download is logged.
        Common::logReportExport($report->name, 'custom:' . $report->id, [
            'from' => $request->Form_formdate, 'to' => $request->Form_todate, 'filters' => $report->query_params['filters'] ?? [],
        ], (string) $request->format, count($result['rows']));
        return $this->exportReport($result, $report, $request->format);
    }
    private function exportReport($result, $report, $format)
    {
        $columns = $result['columns'];
        $data    = $result['rows'];

        // Every export carries the WAI Insights too. Use the cached analysis if
        // present, otherwise generate it now (gracefully '' if the AI is down).
        $insights = $this->aiAnalysisText($report, $columns, $data, true);

        switch ($format)
        {
            case 'pdf':
                $pdf = Pdf::loadView('resorts.reports.pdf', [
                    'report'       => $report,
                    'data'         => $data,
                    'columns'      => $columns,
                    'insightsHtml' => $insights !== '' ? $this->markdownToHtml($insights) : '',
                ]);
                return $pdf->download($report->name.'.pdf');

            case 'excel':
                return Excel::download(new ReportExport($data, $columns, $this->markdownToLines($insights)), $report->name.'.xlsx');

            case 'csv':
                $export = new ReportExport($data, $columns, $this->markdownToLines($insights));
                $export->prefixFormulas = true; // R11-D2: Excel evaluates raw CSV text
                return Excel::download($export, $report->name.'.csv');

            default:
                abort(400, 'Unsupported export format');
        }
    }

    /**
     * Resolve the WAI Insights ("explain this report") text: the stored
     * analysis when present, otherwise the AI call is queued (Wave C,
     * App\Services\Ai\ReportExplain) and a computed summary is returned.
     */
    private function aiAnalysisText($report, array $columns, array $rows, bool $forExport = false): string
    {
        // R-02: the AI analysis used to be cached once on the report row
        // (AiInsights) and served to every viewer verbatim — the rows it
        // was generated from are department-scoped per viewer (see
        // runReport()), so a HOD opening a report an HR user had already
        // generated the insight for saw HR's whole-resort analysis
        // narrated back to them, not their own department's. Cache per
        // (report, viewer scope) instead, so each distinct scope gets its
        // own analysis of its own data. The key also carries the sha256 of
        // the exact payload (People AI §2), so another date range or changed
        // data gets its own analysis instead of the first one generated.
        $scopedDeptIds = Common::getScopedDepartmentIds();
        $scopeKey = is_array($scopedDeptIds) ? implode('-', $scopedDeptIds) : 'all';

        // R-04 item 3: never forward bank/passport numbers or (for a
        // below-HR-level viewer) raw salary figures to the external AI
        // service, regardless of what the viewer is entitled to see on
        // screen.
        [$columns, $rows] = Common::stripSensitiveReportColumnsForAi($columns, $rows, $this->resort);

        $reportInfo = [
            "name"        => $report->name,
            "resort_id"   => $this->resort->resort_id,
            "description" => $report->description,
            "created_at"  => $report->created_at->format('d/m/Y'),
        ];
        $formattedData = [];
        foreach ($rows as $row) {
            $row['report'] = $reportInfo;
            $formattedData[] = $row;
        }
        $requestData = ['resort_data' => ['additionalProp1' => ['columns' => $columns, 'data' => $formattedData]]];

        $jsonData = json_encode($requestData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $cacheKey = "report_ai_insight:{$report->id}:{$scopeKey}:" . hash('sha256', $jsonData);
        // Wave C: never wait on the AI service here — stored analysis, else queue it and explain from the numbers.
        $analysisText = \App\Services\Ai\ReportExplain::get((int) $this->resort->resort_id, $jsonData, $cacheKey);
        return $analysisText ?? \App\Services\Ai\ReportExplain::fallback((string) $report->name, $columns, $rows, !$forExport);
    }

    /**
     * Minimal Markdown -> HTML for the insights block in PDF exports. Handles the
     * subset the AI emits: #/##/### headings, **bold**, and - / * bullet lists.
     */
    private function markdownToHtml(string $md): string
    {
        $lines = preg_split('/\r\n|\r|\n/', $md);
        $html = '';
        $inList = false;
        $closeList = function () use (&$html, &$inList) {
            if ($inList) { $html .= "</ul>\n"; $inList = false; }
        };
        $inline = function ($text) {
            $text = e($text);
            $text = preg_replace('/\*\*(.+?)\*\*/s', '<strong>$1</strong>', $text);
            return $text;
        };
        foreach ($lines as $line) {
            $trim = trim($line);
            if ($trim === '') { $closeList(); continue; }
            if (preg_match('/^(#{1,6})\s+(.*)$/', $trim, $m)) {
                $closeList();
                $level = min(strlen($m[1]) + 1, 6); // shift so # -> h2 etc.
                $html .= "<h{$level}>" . $inline($m[2]) . "</h{$level}>\n";
            } elseif (preg_match('/^[-*]\s+(.*)$/', $trim, $m)) {
                if (!$inList) { $html .= "<ul>\n"; $inList = true; }
                $html .= '<li>' . $inline($m[1]) . "</li>\n";
            } else {
                $closeList();
                $html .= '<p>' . $inline($trim) . "</p>\n";
            }
        }
        $closeList();
        return $html;
    }

    /**
     * Strip Markdown markers to plain text lines for spreadsheet/CSV exports.
     */
    private function markdownToLines(string $md): array
    {
        if ($md === '') { return []; }
        $out = [];
        foreach (preg_split('/\r\n|\r|\n/', $md) as $line) {
            $t = trim($line);
            $t = preg_replace('/^#{1,6}\s+/', '', $t);   // headings
            $t = preg_replace('/^[-*]\s+/', '• ', $t);    // bullets
            $t = preg_replace('/\*\*(.+?)\*\*/s', '$1', $t); // bold
            $out[] = $t;
        }
        return $out;
    }
    public function edit($id)
    {
        // R-01 item 5: this only ever ran behind the middleware's blanket
        // 'view' permission check — anyone who could see a report could
        // edit it, regardless of whether they hold the "edit" level.
        if (Common::checkRouteWisePermission('resort.report.index', config('settings.resort_permissions.edit')) == false) {
            return abort(403, 'Unauthorized access');
        }

        $page_title = 'Edit Report';
        $report = $this->ownReports()->findOrFail(base64_decode($id));
        $this->assertReportAccessible($report);
        // Same curated vocabulary as create — never expose raw tables/columns.
        $catalog = $this->reportFieldCatalog();
        $params  = $report->query_params ?? [];
        $selected = [
            'module' => $params['module'] ?? '',
            'entity' => $params['entity'] ?? '',
            'fields' => $params['fields'] ?? [],
        ];
        return view('resorts.reports.edit', compact('report', 'catalog', 'selected', 'page_title'));
    }

    public function destroy($id)
    {
        // R-01 item 5: this only ever ran behind the middleware's blanket
        // 'view' permission check — anyone who could see a report could
        // delete it, regardless of whether they hold the "delete" level.
        if (Common::checkRouteWisePermission('resort.report.index', config('settings.resort_permissions.delete')) == false) {
            return response()->json(['success' => false, 'message' => 'Unauthorized access'], 403);
        }

        $decoded = is_numeric($id) ? (int) $id : base64_decode($id);
        $report = $this->ownReports()->find($decoded);
        if (!$report) {
            return response()->json(['success' => false, 'message' => 'Report not found'], 404);
        }
        $report->delete();
        return response()->json(['success' => true, 'message' => 'Report deleted successfully.']);
    }

    public function AiInsideReport(Request $request)
    {
        $report_id  = base64_decode($request->report_id);
        $todate     = $request->todate;
        $formdate   = $request->formdate;
        $report = $this->ownReports()->findOrFail($report_id);
        $this->assertReportAccessible($report);

        // Data is already resolved to business labels -> display values. QA L2: from, then to.
        $result  = $this->runReport($report_id, $formdate, $todate);

        // Cached insight wins; otherwise call the AI service once and cache it.
        $analysisText = $this->aiAnalysisText($report, $result['columns'], $result['rows']);

        return response()->json(['status' => true, 'data' => $analysisText]);
    }

}   