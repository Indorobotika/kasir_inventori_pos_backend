<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class EcomAdminMiddleware
{
    private function extractBearerToken($request)
    {
        $candidates = [
            (string) $request->header('Authorization', ''),
            (string) $request->server('HTTP_AUTHORIZATION', ''),
            (string) $request->server('REDIRECT_HTTP_AUTHORIZATION', ''),
        ];

        if ($candidates[0] === '' && function_exists('getallheaders')) {
            $headers = getallheaders();
            if (is_array($headers)) {
                foreach ($headers as $key => $val) {
                    if (strtolower((string) $key) === 'authorization') {
                        $candidates[] = (string) $val;
                        break;
                    }
                }
            }
        }

        foreach ($candidates as $header) {
            if ($header !== '' && preg_match('/Bearer\s+(.+)$/i', trim($header), $matches)) {
                return trim($matches[1]);
            }
        }

        return '';
    }

    private function decodeBase64Payload($b64)
    {
        if (!is_string($b64) || $b64 === '') {
            return null;
        }

        $standardB64 = strtr($b64, '-_', '+/');
        $padLen = strlen($standardB64) % 4;
        if ($padLen > 0) {
            $standardB64 .= str_repeat('=', 4 - $padLen);
        }

        $raw = base64_decode($standardB64, true);
        if ($raw === false || $raw === '') {
            return null;
        }

        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : null;
    }

    public function handle($request, Closure $next)
    {
        $token = $this->extractBearerToken($request);
        $parts = explode('.', $token);

        if ($token === '' || count($parts) !== 2) {
            return response()->json([
                'status' => 'error',
                'message' => 'Token admin tidak valid.',
            ], 401);
        }

        list($payloadB64, $sig) = $parts;
        if ($payloadB64 === '' || $sig === '') {
            return response()->json([
                'status' => 'error',
                'message' => 'Token admin tidak valid.',
            ], 401);
        }

        $secret = config('app.key') ?: 'smartfarming_ecom_secret_key_2026';
        $expectedSig = hash_hmac('sha256', $payloadB64, $secret);

        if (!hash_equals($expectedSig, $sig)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Tanda tangan token tidak valid.',
            ], 401);
        }

        $payload = $this->decodeBase64Payload($payloadB64);
        if (
            !$payload
            || empty($payload['uid'])
            || empty($payload['exp'])
            || !is_numeric($payload['uid'])
            || !is_numeric($payload['exp'])
            || time() > (int) $payload['exp']
        ) {
            return response()->json([
                'status' => 'error',
                'message' => 'Sesi admin berakhir atau tidak valid.',
            ], 401);
        }

        $admin = DB::table('admin_users')
            ->where('id', (int) $payload['uid'])
            ->first();

        if (!$admin) {
            return response()->json([
                'status' => 'error',
                'message' => 'Akun admin tidak ditemukan.',
            ], 401);
        }

        if (Schema::hasColumn('admin_users', 'is_active') && (int) ($admin->is_active ?? 1) !== 1) {
            return response()->json([
                'status' => 'error',
                'message' => 'Akun admin sedang nonaktif.',
            ], 403);
        }

        $request->attributes->set('ecom_admin', $admin);

        return $next($request);
    }
}