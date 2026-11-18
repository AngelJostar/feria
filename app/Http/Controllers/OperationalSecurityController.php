<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class OperationalSecurityController extends Controller
{
    public function index(): View
    {
        return view('admin.operational-security');
    }

    public function show(): JsonResponse
    {
        $unresolved = DB::table('circle_mainnet_transfers')->where('state', 'SUBMITTING')->where('submitted_at', '<=', now()->subMinutes(15))->count()
            + DB::table('customer_usdt_transfers')->where('state', 'SUBMITTING')->where('submitted_at', '<=', now()->subMinutes(15))->count();
        $drafts = DB::table('circle_mainnet_transfers')->where('state', 'DRAFT')->where('created_at', '<=', now()->subMinutes(5))->count()
            + DB::table('customer_usdt_transfers')->where('state', 'DRAFT')->where('created_at', '<=', now()->subMinutes(5))->count();
        $invalidDates = DB::table('circle_mainnet_transfers')->whereIn('state', ['DRAFT', 'SUBMITTING'])->where(function ($query): void {
            $query->where('created_at', '>', now())->orWhere('submitted_at', '>', now());
        })->count() + DB::table('customer_usdt_transfers')->whereIn('state', ['DRAFT', 'SUBMITTING'])->where(function ($query): void {
            $query->where('created_at', '>', now())->orWhere('submitted_at', '>', now());
        })->count();
        $observations = [
            ['id' => 'access-budget', 'label' => 'Presupuestos de acceso agotados', 'count' => 0, 'level' => 'review', 'detail' => 'Identidades que superaron diez intentos de acceso en la ventana actual de diez minutos. El contador incluye solicitudes de acceso y no acredita una intrusión.', 'nextStep' => 'Revisar el uso del acceso y esperar a que termine la ventana antes de nuevos intentos.'],
            ['id' => 'api-budget', 'label' => 'Presupuestos de API agotados', 'count' => 0, 'level' => 'review', 'detail' => 'Ámbitos que superaron 60 solicitudes en una ventana activa de 60 segundos. El contador no equivale al número de peticiones rechazadas.', 'nextStep' => 'Revisar consultas repetidas y respetar el plazo indicado por Retry-After.'],
            ['id' => 'unresolved-sends', 'label' => 'Envíos sin resultado por revisar', 'count' => $unresolved, 'level' => 'review', 'detail' => 'Solicitudes USDC o USDT que permanecen en SUBMITTING durante al menos quince minutos. Pueden corresponder a respuestas perdidas o demoras del proveedor.', 'nextStep' => 'Conciliar la referencia existente con el proveedor; conservar el bloqueo y evitar un nuevo envío.'],
            ['id' => 'expired-drafts', 'label' => 'Borradores vencidos', 'count' => $drafts, 'level' => 'info', 'detail' => 'Borradores USDC o USDT con cinco minutos o más. Su confirmación queda bloqueada por el motor.', 'nextStep' => 'Descartar el borrador desde su flujo y preparar uno nuevo si el usuario desea continuar.'],
            ['id' => 'invalid-dates', 'label' => 'Fechas de operación por revisar', 'count' => $invalidDates, 'level' => 'review', 'detail' => 'Registros activos con fechas inválidas o posteriores al momento de consulta.', 'nextStep' => 'Revisar el origen del registro y el reloj del sistema antes de operar; este panel no modifica las fechas.'],
        ];

        return response()->json(['checkedAt' => now()->toIso8601String(), 'mode' => 'READ_ONLY', 'state' => collect($observations)->contains(fn ($o) => $o['level'] === 'review' && $o['count'] > 0) ? 'REVIEW_REQUIRED' : 'NO_SIGNALS_IN_SCOPE', 'observations' => $observations, 'scope' => 'Agregados locales de acceso, límites de solicitudes y operaciones USDC/Base y USDT/Ethereum. Consulta bajo demanda.', 'limitations' => ['La ausencia de estas señales no acredita que el sistema esté libre de incidentes.', 'Esta consulta no comprueba blockchain, MFA de la cuenta de plataforma, reservas ni seguridad de proveedores.', 'No hay vigilancia continua, envío automático de alertas ni un agente de IA activo en este panel.', 'Este panel no reintenta envíos, descarta borradores ni modifica cuentas o credenciales.']])->header('Cache-Control', 'no-store, private');
    }
}
