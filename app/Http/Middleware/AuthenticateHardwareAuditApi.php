<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateHardwareAuditApi
{
    /**
     * Authorize Hardware Audit REST API calls via either:
     * 1. Valid X-API-Token / Authorization: Bearer token, OR
     * 2. Authenticated IT staff session (super_admin, admin, technician).
     */
    public function handle(Request $request, Closure $next): Response
    {
        // 1. Check API Token Header (X-API-Token or Bearer Token)
        $providedToken = trim((string) ($request->header('X-API-Token') ?: $request->bearerToken() ?: ''));
        $expectedToken = $this->resolveExpectedToken();

        if ($providedToken !== '') {
            if ($expectedToken !== '' && hash_equals($expectedToken, $providedToken)) {
                return $next($request);
            }

            return response()->json([
                'success' => false,
                'message' => 'Unauthorized: ค่า X-API-Token หรือ Bearer Token ไม่ถูกต้อง',
            ], 401);
        }

        // 2. Fallback: Authenticated IT Staff / Admin Session
        $user = Auth::guard('web')->user() ?? Auth::user();
        if ($user) {
            if (!$user->is_active) {
                return response()->json([
                    'success' => false,
                    'message' => 'บัญชีผู้ใช้งานถูกระงับการใช้งาน',
                ], 403);
            }

            if ($user->isSuperAdmin() || $user->isAdmin() || $user->isTechnician()) {
                return $next($request);
            }

            return response()->json([
                'success' => false,
                'message' => 'Forbidden: เฉพาะผู้ดูแลระบบหรือเจ้าหน้าที่ไอทีเท่านั้นที่มีสิทธิ์เข้าถึง API นี้',
            ], 403);
        }

        return response()->json([
            'success' => false,
            'message' => 'Unauthorized: กรุณาระบุ Header X-API-Token ที่ถูกต้อง หรือเข้าสู่ระบบด้วยสิทธิ์เจ้าหน้าที่ไอที',
        ], 401);
    }

    protected function resolveExpectedToken(): string
    {
        $dbToken = '';
        try {
            if (function_exists('setting')) {
                $dbToken = trim((string) setting('hardware_audit_api_token', ''));
            }
        } catch (\Throwable $e) {
            $dbToken = '';
        }

        if ($dbToken !== '') {
            return $dbToken;
        }

        return trim((string) env('HARDWARE_AUDIT_API_TOKEN', 'thc_audit_secure_token'));
    }
}
