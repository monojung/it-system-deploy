<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use App\Models\DataRequest;
use App\Models\Department;
use App\Models\AuditLog;

class DataRequestController extends Controller
{
    public function index(Request $request)
    {
        $user = Auth::user();
        $query = DataRequest::with(['user', 'department', 'handler'])->orderBy('id', 'desc');

        // Regular users can only see their own requests
        if ($user->isUser()) {
            $query->where('user_id', $user->id);
        }

        // Filters
        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        if ($request->filled('urgency')) {
            $query->where('urgency', $request->urgency);
        }

        if ($request->filled('department_id')) {
            $query->where('department_id', $request->department_id);
        }

        if ($request->filled('search')) {
            $s = trim($request->search);
            $query->where(function ($q) use ($s) {
                $q->where('request_no', 'like', "%{$s}%")
                  ->orWhere('title', 'like', "%{$s}%")
                  ->orWhere('criteria_detail', 'like', "%{$s}%");
            });
        }

        $perPage = (int) $request->input('per_page', 10);
        if (!in_array($perPage, [10, 20, 50, 100])) {
            $perPage = 10;
        }

        $requests = $query->paginate($perPage)->withQueryString();
        $departments = Department::where('is_active', true)->orderBy('name')->get();

        // Statistics
        $stats = [
            'total' => $user->isUser() ? DataRequest::where('user_id', $user->id)->count() : DataRequest::count(),
            'pending' => $user->isUser() ? DataRequest::where('user_id', $user->id)->where('status', 'pending')->count() : DataRequest::where('status', 'pending')->count(),
            'in_progress' => $user->isUser() ? DataRequest::where('user_id', $user->id)->whereIn('status', ['approved', 'in_progress'])->count() : DataRequest::whereIn('status', ['approved', 'in_progress'])->count(),
            'completed' => $user->isUser() ? DataRequest::where('user_id', $user->id)->where('status', 'completed')->count() : DataRequest::where('status', 'completed')->count(),
        ];

        return view('data_requests.index', compact('requests', 'departments', 'stats'));
    }

    public function create(Request $request)
    {
        $user = Auth::user();
        $departments = Department::where('is_active', true)->orderBy('name')->get();
        $cloneRequest = null;

        if ($request->filled('clone_id')) {
            $existing = DataRequest::find($request->clone_id);
            if ($existing && (!$user->isUser() || $existing->user_id === $user->id || $user->isAdmin() || $user->isTechnician())) {
                $cloneRequest = $existing;
            }
        }

        return view('data_requests.create', compact('departments', 'user', 'cloneRequest'));
    }

    public function store(Request $request)
    {
        $request->validate([
            'title' => 'required|string|max:255',
            'objective_type' => 'required|string|in:ha_quality,research,executive,external,other',
            'objective_detail' => 'nullable|string|max:1000',
            'data_start_date' => 'nullable|date',
            'data_end_date' => 'nullable|date|after_or_equal:data_start_date',
            'criteria_detail' => 'required|string|max:3000',
            'file_format' => 'required|string|in:excel,csv,pdf,text',
            'urgency' => 'required|string|in:normal,urgent,very_urgent',
            'pdpa_consent' => 'accepted',
            'department_id' => 'nullable|exists:it_departments,id',
            'sample_file' => 'nullable|file|mimes:jpg,jpeg,png,gif,pdf,xls,xlsx,csv,doc,docx,zip|max:10240',
            're_request_from_id' => 'nullable|exists:it_data_requests,id',
        ]);

        $user = Auth::user();
        $reqNo = DataRequest::generateRequestNo();

        $samplePath = null;
        $sampleName = null;
        if ($request->hasFile('sample_file')) {
            $file = $request->file('sample_file');
            $allowedSampleExts = ['jpg', 'jpeg', 'png', 'gif', 'pdf', 'xls', 'xlsx', 'csv', 'doc', 'docx', 'zip'];
            $ext = strtolower($file->getClientOriginalExtension());
            if (!in_array($ext, $allowedSampleExts, true)) {
                return back()->withInput()->withErrors(['sample_file' => 'ชนิดไฟล์ตัวอย่างไม่ได้รับอนุญาต']);
            }
            $sampleName = basename($file->getClientOriginalName());
            $filename = 'sample_' . time() . '_' . uniqid() . '.' . $ext;
            $dir = storage_path('app/private/data_requests_samples');
            if (!is_dir($dir)) {
                mkdir($dir, 0755, true);
            }
            $file->move($dir, $filename);
            $samplePath = 'private/data_requests_samples/' . $filename;
        }

        $dataRequest = DataRequest::create([
            'request_no' => $reqNo,
            'user_id' => $user->id,
            'department_id' => $request->department_id ?: $user->department_id,
            'title' => $request->title,
            'objective_type' => $request->objective_type,
            'objective_detail' => $request->objective_detail,
            'data_start_date' => $request->data_start_date,
            'data_end_date' => $request->data_end_date,
            'criteria_detail' => $request->criteria_detail,
            'sample_file' => $samplePath,
            'sample_filename' => $sampleName,
            'file_format' => $request->file_format,
            'urgency' => $request->urgency,
            're_request_from_id' => $request->re_request_from_id,
            'pdpa_consent' => true,
            'status' => 'pending',
        ]);

        // Send MOPH Notify notification for new data request
        try {
            \App\Services\MophNotifyService::sendDataRequestNotification($dataRequest, 'created');
            \App\Services\UserLineNotificationService::notifyDataRequestUser($dataRequest, 'created');
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Failed sending data request notification: ' . $e->getMessage());
        }

        return redirect()->route('data-requests.show', $dataRequest->id)
            ->with('success', "ยื่นคำขอข้อมูลสารสนเทศรหัส {$reqNo} เรียบร้อยแล้ว กลุ่มงานสุขภาพดิจิทัลจะดำเนินการตรวจสอบต่อไป");
    }

    public function show($id)
    {
        $user = Auth::user();
        $dataRequest = DataRequest::with(['user', 'department', 'handler', 'reRequestFrom'])->findOrFail($id);

        // Access check
        if ($user->isUser() && $dataRequest->user_id !== $user->id) {
            abort(403, 'คุณไม่มีสิทธิ์เข้าถึงคำขอข้อมูลสารสนเทศนี้');
        }

        $sqlPresets = [
            [
                'name' => '1. 10 อันดับโรคผู้ป่วยนอก (Top 10 OPD Diagnoses)',
                'description' => 'จัดอันดับโรคที่มารับบริการมากที่สุด พร้อมชื่อโรคภาษาไทย',
                'sql' => "SELECT ov.pdx AS icd10, icd.name AS icd10_name, COUNT(ov.vn) AS total_visit, COUNT(DISTINCT ov.hn) AS total_patient\nFROM ovst ov\nLEFT JOIN icd101 icd ON ov.pdx = icd.code\nWHERE ov.vstdate BETWEEN ':start_date' AND ':end_date'\n  AND ov.pdx IS NOT NULL AND ov.pdx != ''\nGROUP BY ov.pdx, icd.name\nORDER BY total_visit DESC\nLIMIT 10;",
            ],
            [
                'name' => '2. ผู้ป่วยคลินิกพิเศษ NCD เบาหวาน/ความดัน (DM & HT)',
                'description' => 'รายชื่อและข้อมูลตรวจวัดผู้ป่วยคลินิกเบาหวานและความดันโลหิตสูง',
                'sql' => "SELECT ov.vstdate, ov.hn, pt.pname, pt.fname, pt.lname, pt.cid, TIMESTAMPDIFF(YEAR, pt.birthday, ov.vstdate) AS age_y,\n       ov.pdx, ptt.name AS pttype_name, op.bps, op.bpd, op.bw\nFROM ovst ov\nINNER JOIN patient pt ON ov.hn = pt.hn\nLEFT JOIN pttype ptt ON ov.pttype = ptt.pttype\nLEFT JOIN opdscreen op ON ov.vn = op.vn\nWHERE ov.vstdate BETWEEN ':start_date' AND ':end_date'\n  AND (ov.pdx LIKE 'E10%' OR ov.pdx LIKE 'E11%' OR ov.pdx LIKE 'E14%' OR ov.pdx LIKE 'I10%')\nORDER BY ov.vstdate DESC\nLIMIT 500;",
            ],
            [
                'name' => '3. สรุปผู้ป่วยนอกจำแนกตามสิทธิการรักษา (Visits by PTTYPE)',
                'description' => 'สรุปจำนวนครั้งและจำนวนคนแยกตามสิทธิ เช่น บัตรทอง, ประกันสังคม, ข้าราชการ',
                'sql' => "SELECT ptt.pttype, ptt.name AS pttype_name, COUNT(ov.vn) AS total_visits, COUNT(DISTINCT ov.hn) AS total_patients\nFROM ovst ov\nLEFT JOIN pttype ptt ON ov.pttype = ptt.pttype\nWHERE ov.vstdate BETWEEN ':start_date' AND ':end_date'\nGROUP BY ptt.pttype, ptt.name\nORDER BY total_visits DESC;",
            ],
            [
                'name' => '4. ข้อมูลการส่งต่อผู้ป่วยนอก (OPD Refer Out)',
                'description' => 'สถิติการส่งต่อผู้ป่วยไปรับการรักษาต่อยังโรงพยาบาลแม่ข่าย',
                'sql' => "SELECT ro.refer_date, ro.hn, pt.fname, pt.lname, ro.pdx, ro.refer_hospcode, hosp.name AS hosp_name, ro.refer_cause\nFROM referout ro\nINNER JOIN patient pt ON ro.hn = pt.hn\nLEFT JOIN hospcode hosp ON ro.refer_hospcode = hosp.hospcode\nWHERE ro.refer_date BETWEEN ':start_date' AND ':end_date'\nORDER BY ro.refer_date DESC\nLIMIT 500;",
            ],
            [
                'name' => '5. รายการสั่งตรวจทางห้องปฏิบัติการ (OPD Lab Orders)',
                'description' => 'รายการตรวจทางห้องปฏิบัติการและผลการตรวจผู้ป่วยนอก',
                'sql' => "SELECT lh.order_date, lh.hn, pt.fname, pt.lname, li.lab_items_name, lr.lab_order_result, li.lab_items_unit\nFROM lab_head lh\nINNER JOIN lab_order lr ON lh.lab_order_number = lr.lab_order_number\nINNER JOIN lab_items li ON lr.lab_items_code = li.lab_items_code\nINNER JOIN patient pt ON lh.hn = pt.hn\nWHERE lh.order_date BETWEEN ':start_date' AND ':end_date'\nORDER BY lh.order_date DESC\nLIMIT 500;",
            ],
        ];

        return view('data_requests.show', compact('dataRequest', 'sqlPresets'));
    }

    public function updateStatus(Request $request, $id)
    {
        $user = Auth::user();
        if ($user->isUser()) {
            abort(403, 'เฉพาะเจ้าหน้าที่ไอทีหรือผู้ดูแลระบบเท่านั้น');
        }

        $request->validate([
            'status' => 'required|string|in:approved,in_progress,rejected',
            'admin_notes' => 'nullable|string|max:1000',
        ]);

        $dataRequest = DataRequest::findOrFail($id);
        $data = [
            'status' => $request->status,
            'handler_id' => $user->id,
            'admin_notes' => $request->admin_notes ?: $dataRequest->admin_notes,
        ];

        $dataRequest->update($data);

        // Send MOPH Notify notification for status update
        try {
            \App\Services\MophNotifyService::sendDataRequestNotification($dataRequest, $request->status, $request->admin_notes);
            \App\Services\UserLineNotificationService::notifyDataRequestUser($dataRequest, $request->status, $request->admin_notes);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Failed sending data request status notification: ' . $e->getMessage());
        }

        return back()->with('success', "อัปเดตสถานะคำขอเป็น '{$dataRequest->status_label}' เรียบร้อยแล้ว");
    }

    public function complete(Request $request, $id)
    {
        $user = Auth::user();
        if ($user->isUser()) {
            abort(403, 'เฉพาะเจ้าหน้าที่ไอทีหรือผู้ดูแลระบบเท่านั้น');
        }

        $request->validate([
            'sql_query' => 'nullable|string',
            'admin_notes' => 'nullable|string|max:1000',
            'result_file' => 'nullable|file|mimes:csv,txt,xls,xlsx,pdf,doc,docx,zip,json,jpg,jpeg,png|max:20480', // 20MB max
        ]);

        $dataRequest = DataRequest::findOrFail($id);

        $updateData = [
            'status' => 'completed',
            'handler_id' => $user->id,
            'sql_query' => $request->sql_query,
            'admin_notes' => $request->admin_notes ?: $dataRequest->admin_notes,
            'completed_at' => now(),
        ];

        if ($request->hasFile('result_file')) {
            $file = $request->file('result_file');
            $allowedResultExts = ['csv', 'txt', 'xls', 'xlsx', 'pdf', 'doc', 'docx', 'zip', 'json', 'jpg', 'jpeg', 'png'];
            $ext = strtolower($file->getClientOriginalExtension());
            if (!in_array($ext, $allowedResultExts, true)) {
                return back()->withErrors(['result_file' => 'ชนิดไฟล์ผลลัพธ์ไม่ได้รับอนุญาต (รองรับเฉพาะเอกสาร/ตาราง/รูปภาพ/ZIP)']);
            }
            $filename = 'data_' . $dataRequest->id . '_' . time() . '_' . uniqid() . '.' . $ext;
            $dir = storage_path('app/private/data_requests');
            if (!is_dir($dir)) {
                mkdir($dir, 0755, true);
            }
            $file->move($dir, $filename);
            $updateData['result_file'] = 'private/data_requests/' . $filename;
        }

        $dataRequest->update($updateData);

        // Send MOPH Notify notification for completed data request
        try {
            \App\Services\MophNotifyService::sendDataRequestNotification($dataRequest, 'completed', $dataRequest->admin_notes);
            \App\Services\UserLineNotificationService::notifyDataRequestUser($dataRequest, 'completed', $dataRequest->admin_notes);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Failed sending data request completion notification: ' . $e->getMessage());
        }

        return back()->with('success', "บันทึกข้อมูลและปิดงานคำขอสารสนเทศเรียบร้อยแล้ว ผู้ขอสามารถดาวน์โหลดไฟล์ข้อมูลได้ทันที");
    }

    /**
     * Resolve a stored result/sample file safely from private storage (or legacy public uploads).
     */
    protected function resolveStoredFilePath(?string $relativePath): ?string
    {
        if (empty($relativePath)) {
            return null;
        }

        $cleanRel = ltrim(str_replace('\\', '/', $relativePath), '/');
        if (str_contains($cleanRel, '..') || str_contains($cleanRel, "\0")) {
            return null;
        }

        $candidates = [
            [storage_path('app/private'), storage_path('app/' . $cleanRel)],
            [public_path('uploads'), public_path($cleanRel)],
        ];

        foreach ($candidates as [$allowedRoot, $fullPath]) {
            $realRoot = realpath($allowedRoot);
            $realFile = realpath($fullPath);
            if ($realRoot !== false && $realFile !== false && is_file($realFile)) {
                $rootPrefix = rtrim(str_replace('\\', '/', $realRoot), '/') . '/';
                $normFile = str_replace('\\', '/', $realFile);
                if (str_starts_with($normFile, $rootPrefix)) {
                    return $realFile;
                }
            }
        }

        return null;
    }

    /**
     * Validate that a user-provided HosXP SQL query is strictly single-statement read-only.
     * Returns an error message string if rejected, or null if safe.
     */
    protected function validateReadOnlySql(string $sql): ?string
    {
        $trimmed = trim($sql);
        if ($trimmed === '') {
            return 'กรุณาระบุคำสั่ง SQL';
        }

        // Remove string literals when scanning for comments, semicolons, and keywords
        $stripped = preg_replace("/'(?:\\\\.|''|[^'])*'|\"(?:\\\\.|\"\"|[^\"])*\"/", "''", $trimmed);
        // Strip SQL comments (/* ... */, -- ..., # ...)
        $stripped = preg_replace('/\/\*.*?\*\//s', ' ', (string) $stripped);
        $stripped = preg_replace('/(--[^\r\n]*|#[^\r\n]*)/', ' ', (string) $stripped);
        $stripped = trim((string) $stripped);

        // Allow at most a single trailing semicolon (reject stacked multi-statements)
        $withoutTrailingSemi = rtrim($stripped, "; \t\n\r");
        if (str_contains($withoutTrailingSemi, ';')) {
            return 'ไม่อนุญาตให้รันหลายคำสั่ง SQL พร้อมกัน (Stacked Queries) เพื่อความปลอดภัยของระบบ';
        }

        if (!preg_match('/^(SELECT|WITH|SHOW|DESCRIBE|EXPLAIN)\b/i', $withoutTrailingSemi)) {
            return 'อนุญาตเฉพาะคำสั่งอ่านข้อมูล (SELECT / WITH / SHOW / DESCRIBE / EXPLAIN) เท่านั้น';
        }

        if (preg_match('/\b(INSERT|UPDATE|DELETE|DROP|ALTER|TRUNCATE|REPLACE|CREATE|GRANT|REVOKE|EXEC|EXECUTE|CALL|LOAD_FILE|OUTFILE|DUMPFILE|LOCK|UNLOCK|SET|HANDLER|PREPARE|DEALLOCATE|DO|SLEEP|BENCHMARK)\b/i', $withoutTrailingSemi, $matches)) {
            $bad = strtoupper($matches[1]);
            return "ไม่อนุญาตให้ใช้คำสั่ง {$bad} เพื่อความปลอดภัยของระบบ";
        }

        return null;
    }

    public function downloadResult($id)
    {
        $user = Auth::user();
        $dataRequest = DataRequest::findOrFail($id);

        if ($user->isUser() && $dataRequest->user_id !== $user->id) {
            abort(403, 'คุณไม่มีสิทธิ์ดาวน์โหลดไฟล์นี้');
        }

        $resolvedPath = $this->resolveStoredFilePath($dataRequest->result_file);
        if ($resolvedPath === null) {
            return back()->withErrors(['download' => 'ไม่พบไฟล์ข้อมูลผลลัพธ์ในระบบ']);
        }

        $dataRequest->increment('download_count');

        AuditLog::record('download', 'data_requests', "ดาวน์โหลดผลลัพธ์คำขอข้อมูล {$dataRequest->request_no} (ครั้งที่ {$dataRequest->download_count})", $dataRequest);

        return response()->download($resolvedPath);
    }

    public function downloadSample($id)
    {
        $user = Auth::user();
        $dataRequest = DataRequest::findOrFail($id);

        if ($user->isUser() && $dataRequest->user_id !== $user->id) {
            abort(403, 'คุณไม่มีสิทธิ์ดาวน์โหลดไฟล์นี้');
        }

        $resolvedPath = $this->resolveStoredFilePath($dataRequest->sample_file);
        if ($resolvedPath === null) {
            return back()->withErrors(['download' => 'ไม่พบไฟล์ตัวอย่างที่แนบไว้ในระบบ']);
        }

        AuditLog::record('download_sample', 'data_requests', "ดาวน์โหลดไฟล์ตัวอย่าง/แบบฟอร์มคำขอข้อมูล {$dataRequest->request_no}: {$dataRequest->sample_filename}", $dataRequest);

        return response()->download(
            $resolvedPath,
            $dataRequest->sample_filename ?: basename($resolvedPath)
        );
    }

    public function print($id)
    {
        $user = Auth::user();
        $dataRequest = DataRequest::with(['user', 'department', 'handler'])->findOrFail($id);

        if ($user->isUser() && $dataRequest->user_id !== $user->id) {
            abort(403, 'คุณไม่มีสิทธิ์เข้าถึงคำขอข้อมูลสารสนเทศนี้');
        }

        return view('data_requests.print', compact('dataRequest'));
    }

    public function edit($id)
    {
        $user = Auth::user();
        $dataRequest = DataRequest::with(['user', 'department'])->findOrFail($id);

        if ($user->isUser() && ($dataRequest->user_id !== $user->id || $dataRequest->status !== 'pending')) {
            abort(403, 'คุณไม่สามารถแก้ไขคำขอนี้ได้เนื่องจากเจ้าหน้าที่รับเรื่องแล้วหรือไม่มีสิทธิ์');
        }

        $departments = Department::where('is_active', true)->orderBy('name')->get();

        return view('data_requests.edit', compact('dataRequest', 'departments', 'user'));
    }

    public function update(Request $request, $id)
    {
        $user = Auth::user();
        $dataRequest = DataRequest::findOrFail($id);

        if ($user->isUser() && ($dataRequest->user_id !== $user->id || $dataRequest->status !== 'pending')) {
            abort(403, 'คุณไม่สามารถแก้ไขคำขอนี้ได้');
        }

        $request->validate([
            'title' => 'required|string|max:255',
            'objective_type' => 'required|string|in:ha_quality,research,executive,external,other',
            'objective_detail' => 'nullable|string|max:1000',
            'data_start_date' => 'nullable|date',
            'data_end_date' => 'nullable|date|after_or_equal:data_start_date',
            'criteria_detail' => 'required|string|max:3000',
            'file_format' => 'required|string|in:excel,csv,pdf,text',
            'urgency' => 'required|string|in:normal,urgent,very_urgent',
            'department_id' => 'nullable|exists:it_departments,id',
        ]);

        $dataRequest->update([
            'title' => $request->title,
            'objective_type' => $request->objective_type,
            'objective_detail' => $request->objective_detail,
            'data_start_date' => $request->data_start_date,
            'data_end_date' => $request->data_end_date,
            'criteria_detail' => $request->criteria_detail,
            'file_format' => $request->file_format,
            'urgency' => $request->urgency,
            'department_id' => $request->department_id ?: $dataRequest->department_id,
        ]);

        return redirect()->route('data-requests.show', $dataRequest->id)
            ->with('success', 'บันทึกการแก้ไขคำขอข้อมูลสารสนเทศเรียบร้อยแล้ว');
    }

    public function destroy($id)
    {
        $user = Auth::user();
        $dataRequest = DataRequest::findOrFail($id);

        if ($user->isUser() && ($dataRequest->user_id !== $user->id || $dataRequest->status !== 'pending')) {
            abort(403, 'ไม่สามารถยกเลิกคำขอนี้ได้');
        }

        if ($resolvedResult = $this->resolveStoredFilePath($dataRequest->result_file)) {
            @unlink($resolvedResult);
        }
        if ($resolvedSample = $this->resolveStoredFilePath($dataRequest->sample_file)) {
            @unlink($resolvedSample);
        }

        $reqNo = $dataRequest->request_no;
        $dataRequest->delete();

        return redirect()->route('data-requests.index')
            ->with('success', "ยกเลิกคำขอข้อมูลสารสนเทศรหัส {$reqNo} เรียบร้อยแล้ว");
    }

    public function executeQuery(Request $request, $id)
    {
        $user = Auth::user();
        if ($user->isUser()) {
            return response()->json(['success' => false, 'message' => 'เฉพาะเจ้าหน้าที่สารสนเทศเท่านั้น'], 403);
        }

        $sql = trim($request->input('sql_query', ''));
        if ($sqlError = $this->validateReadOnlySql($sql)) {
            return response()->json(['success' => false, 'message' => $sqlError], 422);
        }

        $normalized = strtoupper($sql);
        $cleanSql = rtrim($sql, "; \t\n\r");

        try {
            $hosxpService = app(\App\Services\HosxpService::class);
            $pdo = $hosxpService->getConnection();
            try {
                $pdo->exec('SET SESSION TRANSACTION READ ONLY');
            } catch (\Throwable $e) {
                // Ignore if DB driver/permissions do not support session read-only mode
            }

            $previewSql = $cleanSql;
            if ((str_starts_with($normalized, 'SELECT') || str_starts_with($normalized, 'WITH')) && !preg_match('/\bLIMIT\b/i', $normalized)) {
                $previewSql = "SELECT * FROM ({$cleanSql}) AS _preview_subquery LIMIT 20";
            }

            $start = microtime(true);
            $stmt = $pdo->query($previewSql);
            $latency = round((microtime(true) - $start) * 1000, 2);

            $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
            $columns = [];
            if (!empty($rows)) {
                $columns = array_keys($rows[0]);
            }

            AuditLog::record('execute_sql', 'data_requests', "รัน SQL Preview สำหรับคำขอข้อมูล #{$id} (" . count($rows) . " แถว)", DataRequest::find($id));

            return response()->json([
                'success' => true,
                'columns' => $columns,
                'rows' => $rows,
                'total_rows' => count($rows),
                'latency_ms' => $latency,
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'เกิดข้อผิดพลาดในการรัน SQL: ' . $e->getMessage()
            ], 500);
        }
    }

    public function generateFileFromQuery(Request $request, $id)
    {
        $user = Auth::user();
        if ($user->isUser()) {
            abort(403, 'เฉพาะเจ้าหน้าที่สารสนเทศเท่านั้น');
        }

        $dataRequest = DataRequest::findOrFail($id);
        $sql = trim($request->input('sql_query', ''));
        if ($sqlError = $this->validateReadOnlySql($sql)) {
            return back()->withErrors(['sql_query' => $sqlError]);
        }

        $cleanSql = rtrim($sql, "; \t\n\r");

        try {
            $hosxpService = app(\App\Services\HosxpService::class);
            $pdo = $hosxpService->getConnection();
            try {
                $pdo->exec('SET SESSION TRANSACTION READ ONLY');
            } catch (\Throwable $e) {
                // Ignore if DB driver/permissions do not support session read-only mode
            }

            $stmt = $pdo->query($cleanSql);

            $dir = storage_path('app/private/data_requests');
            if (!is_dir($dir)) {
                mkdir($dir, 0755, true);
            }

            $filename = 'data_req_' . $dataRequest->id . '_' . date('Ymd_His') . '.csv';
            $fullPath = $dir . '/' . $filename;
            $relativeFile = 'private/data_requests/' . $filename;

            $fp = fopen($fullPath, 'w');
            fputs($fp, "\xEF\xBB\xBF"); // UTF-8 BOM

            $rowCount = 0;
            $headerWritten = false;
            while ($row = $stmt->fetch(\PDO::FETCH_ASSOC)) {
                if (!$headerWritten) {
                    fputcsv($fp, array_keys($row));
                    $headerWritten = true;
                }
                fputcsv($fp, array_values($row));
                $rowCount++;
            }
            fclose($fp);

            if ($rowCount === 0 && !$headerWritten) {
                $fp = fopen($fullPath, 'w');
                fputs($fp, "\xEF\xBB\xBF");
                fputcsv($fp, ['ผลลัพธ์: ไม่พบข้อมูลตามเงื่อนไขที่ระบุ']);
                fclose($fp);
            }

            $dataRequest->update([
                'status' => 'completed',
                'handler_id' => $user->id,
                'sql_query' => $sql,
                'result_file' => $relativeFile,
                'admin_notes' => $request->admin_notes ?: "สกัดข้อมูลจากระบบ HosXP อัตโนมัติเรียบร้อยแล้ว (รวม {$rowCount} รายการ)",
                'completed_at' => now(),
            ]);

            // Send MOPH Notify notification for completed data query
            try {
                \App\Services\MophNotifyService::sendDataRequestNotification($dataRequest, 'completed', $dataRequest->admin_notes);
                \App\Services\UserLineNotificationService::notifyDataRequestUser($dataRequest, 'completed', $dataRequest->admin_notes);
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('Failed sending data request query notification: ' . $e->getMessage());
            }

            return back()->with('success', "สกัดข้อมูลและสร้างไฟล์ CSV เรียบร้อยแล้ว (จำนวน {$rowCount} แถว) ผู้ขอสามารถดาวน์โหลดไฟล์ได้ทันที");
        } catch (\Exception $e) {
            return back()->withErrors(['sql_query' => 'เกิดข้อผิดพลาดในการประมวลผล SQL: ' . $e->getMessage()]);
        }
    }

    public function exportCsv(Request $request)
    {
        $user = Auth::user();
        $query = DataRequest::with(['user', 'department', 'handler'])->orderBy('id', 'desc');

        if ($user->isUser()) {
            $query->where('user_id', $user->id);
        }

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }
        if ($request->filled('urgency')) {
            $query->where('urgency', $request->urgency);
        }
        if ($request->filled('department_id')) {
            $query->where('department_id', $request->department_id);
        }
        if ($request->filled('search')) {
            $s = trim($request->search);
            $query->where(function ($q) use ($s) {
                $q->where('request_no', 'like', "%{$s}%")
                  ->orWhere('title', 'like', "%{$s}%")
                  ->orWhere('criteria_detail', 'like', "%{$s}%");
            });
        }

        $list = $query->get();
        $filename = 'data_requests_' . date('Ymd_His') . '.csv';

        AuditLog::record('export', 'data_requests', "ส่งออกรายงานคำขอข้อมูลสารสนเทศเป็นไฟล์ CSV (จำนวน " . count($list) . " รายการ)", null);

        return response()->streamDownload(function () use ($list) {
            $handle = fopen('php://output', 'w');
            fputs($handle, "\xEF\xBB\xBF"); // UTF-8 BOM

            fputcsv($handle, [
                'เลขที่คำขอ',
                'วันที่ยื่นคำขอ',
                'หัวข้อข้อมูลสารสนเทศ',
                'วัตถุประสงค์',
                'รายละเอียดวัตถุประสงค์',
                'หน่วยงาน/แผนก',
                'ผู้ยื่นคำขอ',
                'เบอร์โทรศัพท์',
                'ช่วงเวลาข้อมูลเริ่มต้น',
                'ช่วงเวลาข้อมูลสิ้นสุด',
                'รูปแบบไฟล์',
                'ความเร่งด่วน',
                'สถานะ',
                'เจ้าหน้าที่ผู้รับผิดชอบ',
                'วันที่ดำเนินการเสร็จ',
                'หมายเหตุ/ผลลัพธ์',
            ]);

            foreach ($list as $r) {
                fputcsv($handle, [
                    $r->request_no,
                    $r->created_at->format('Y-m-d H:i:s'),
                    $r->title,
                    $r->objective_label,
                    $r->objective_detail ?? '-',
                    $r->department->name ?? '-',
                    $r->user->name ?? '-',
                    $r->user->phone ?? '-',
                    $r->data_start_date ? $r->data_start_date->format('Y-m-d') : '-',
                    $r->data_end_date ? $r->data_end_date->format('Y-m-d') : '-',
                    strtoupper($r->file_format),
                    $r->urgency_label,
                    $r->status_label,
                    $r->handler->name ?? '-',
                    $r->completed_at ? $r->completed_at->format('Y-m-d H:i:s') : '-',
                    $r->admin_notes ?? '-',
                ]);
            }

            fclose($handle);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }
}
