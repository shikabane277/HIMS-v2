<?php

namespace App\Http\Controllers;

use App\Services\Ai\AiManager;
use App\Support\AuditTrail;
use App\Support\Roles;
use App\Support\SystemSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class IntegrationController extends Controller
{
    public function index(Request $request)
    {
        abort_unless($request->user()?->hasRole(Roles::ADMIN_SLUG), 403);

        $aiConfig = (array) config('services.ai', []);
        $activeProvider = (string) ($aiConfig['default'] ?? 'gemini');
        $providers = [];

        foreach ((array) ($aiConfig['providers'] ?? []) as $key => $cfg) {
            $apiKey = trim((string) ($cfg['api_key'] ?? ''));
            $providers[$key] = [
                'name' => strtoupper((string) ($cfg['label'] ?? $key)),
                'model' => (string) ($cfg['model'] ?? ''),
                'fallback_models' => (array) ($cfg['fallback_models'] ?? []),
                'configured' => $apiKey !== '',
                'masked_key' => $apiKey !== '' ? str_repeat('•', 8).substr($apiKey, -4) : 'Not configured',
                'is_active' => $key === $activeProvider,
            ];
        }

        $aiIncludeComments = SystemSettings::aiIncludeComments();
        $aiRedactNames = SystemSettings::aiRedactNames();

        return view('admin.integrations', compact(
            'activeProvider',
            'providers',
            'aiConfig',
            'aiIncludeComments',
            'aiRedactNames'
        ));
    }

    public function updateAiScheduling(Request $request): RedirectResponse
    {
        abort_unless($request->user()?->hasRole(Roles::ADMIN_SLUG), 403);

        $request->validate([
            'ai_include_comments' => ['nullable', 'in:0,1'],
            'ai_redact_names' => ['nullable', 'in:0,1'],
        ]);

        $includeComments = $request->input('ai_include_comments', '0') === '1' ? '1' : '0';
        $redactNames = $request->input('ai_redact_names', '1') === '0' ? '0' : '1';

        SystemSettings::set(SystemSettings::KEY_AI_INCLUDE_COMMENTS, $includeComments);
        SystemSettings::set(SystemSettings::KEY_AI_REDACT_NAMES, $redactNames);

        AuditTrail::record('ai_integration_settings_updated', 'system_settings', 'ai_settings', afterState: [
            'ai_include_comments' => $includeComments === '1',
            'ai_redact_names' => $redactNames === '1',
        ]);

        return back()->with('success', 'AI integration privacy settings updated.');
    }

    public function testGemini(Request $request, AiManager $ai): RedirectResponse|JsonResponse
    {
        abort_unless($request->user()?->hasRole(Roles::ADMIN_SLUG), 403);

        $start = microtime(true);
        $provider = $ai->provider();
        $reply = $provider->ask(
            'Respond with OK to confirm connectivity.',
            [],
            'You are performing a health check. Reply concisely with OK.'
        );
        $latencyMs = (int) round((microtime(true) - $start) * 1000);

        $ok = trim($reply) !== '' && ! str_starts_with(trim($reply), '⚠️');

        AuditTrail::record('ai_integration_tested', 'system_integrations', 'ai_provider', afterState: [
            'provider' => config('services.ai.default', 'gemini'),
            'ok' => $ok,
            'latency_ms' => $latencyMs,
        ]);

        if ($request->expectsJson()) {
            return response()->json([
                'ok' => $ok,
                'latency_ms' => $latencyMs,
                'message' => $reply,
            ], $ok ? 200 : 502);
        }

        return back()->with($ok ? 'success' : 'error', $ok
            ? "AI provider responded in {$latencyMs}ms: {$reply}"
            : "AI provider check failed ({$latencyMs}ms): {$reply}");
    }
}
