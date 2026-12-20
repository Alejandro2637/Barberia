<?php

namespace App\Http\Controllers;

use App\Enums\EstadoCitas;
use App\Models\Citas;
use App\Models\horario_barberias;
use App\Models\Servicio;
use App\Models\vacacioness;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ReservaController extends Controller
{
    /**
     * Wizard de reserva en 3 pasos (un solo barbero):
     * 1. servicio → 2. fecha/hora → 3. datos y confirmación.
     */
    public function index()
    {
        $servicios = Servicio::orderBy('nombre')->get();

        return view('reservar', compact('servicios'));
    }

    /**
     * GET /disponibilidad?fecha=YYYY-MM-DD[&token=...]
     * Turnos generados desde horario_barberia.duracion (default 15),
     * menos citas activas y vacaciones. Sin parámetro de barbero.
     * El token opcional excluye la propia cita del ocupante (reprogramación).
     */
    public function disponibilidad(Request $request)
    {
        $request->validate([
            'fecha' => 'required|date_format:Y-m-d',
            'token' => 'nullable|string|max:64',
        ]);

        $fecha = $request->input('fecha');
        $carbon = Carbon::parse($fecha)->startOfDay();

        // 0. No devolver turnos de fechas anteriores al día actual:
        // ya pasaron y no se pueden reservar.
        if ($carbon->isBefore(today())) {
            return response()->json([
                'fecha' => $fecha,
                'abierto' => false,
                'motivo' => 'Fecha no válida',
                'turnos' => [],
            ]);
        }

        // 1. Vacaciones: día cerrado. No se devuelve la razón
        // interna del barbero, solo un motivo genérico.
        $vacacion = vacacioness::whereDate('fecha', $fecha)->first();
        if ($vacacion) {
            return response()->json([
                'fecha' => $fecha,
                'abierto' => false,
                'motivo' => 'Día no laborable',
                'turnos' => [],
            ]);
        }

        // 2. Horario del día de la semana (0 = domingo … 6 = sábado).
        $horario = horario_barberias::where('dias_semana', $carbon->dayOfWeek)->first();

        if (! $horario || ! $horario->open || ! $horario->start_dia || ! $horario->end_dia) {
            return response()->json([
                'fecha' => $fecha,
                'abierto' => false,
                'motivo' => 'Cerrado',
                'turnos' => [],
            ]);
        }

        // 3. Generar turnos desde la duración configurada (default 15).
        if (empty($horario->duracion)) {
            $horario->duracion = 15;
        }
        $todos = $horario->generarHorario();

        // 4. Quitar horas ya ocupadas por citas activas.
        // Con token (reprogramación), la propia cita no cuenta como ocupante.
        $exceptoId = $request->filled('token')
            ? Citas::where('cancelacion', $request->input('token'))->value('id')
            : null;

        $ocupadasQuery = Citas::whereDate('fecha_cita', $fecha)
            ->where('estado', '!=', EstadoCitas::Cancelado->value);
        if ($exceptoId) {
            $ocupadasQuery->where('id', '!=', $exceptoId);
        }
        $ocupadas = $ocupadasQuery
            ->pluck('hora_cita')
            ->map(fn ($h) => Carbon::parse($h)->format('H:i'))
            ->all();

        // 5. Si es hoy, quitar horas pasadas.
        $ahora = now()->format('H:i');
        $esHoy = $carbon->isToday();

        $turnos = [];
        foreach ($todos as $hora) {
            $disponible = ! in_array($hora, $ocupadas, true)
                && (! $esHoy || $hora > $ahora);

            $turnos[] = [
                'hora' => $hora,
                'disponible' => $disponible,
            ];
        }

        return response()->json([
            'fecha' => $fecha,
            'abierto' => true,
            'motivo' => null,
            'turnos' => $turnos,
        ]);
    }

    /**
     * Guarda la cita creada desde el wizard.
     * La creación con control de hueco y el correo viven en Citas
     * (Citas::reservar y Citas::enviarConfirmacion), compartidos
     * con SolicitudController para no duplicar lógica.
     */
    public function store(Request $request)
    {
        $data = $request->validate([
            'servicio_id' => 'required|exists:servicios,id',
            'fecha_cita' => 'required|date|after_or_equal:today',
            'hora_cita' => 'required|date_format:H:i',
            'name' => 'required|string|max:255',
            'email' => 'required|email|max:255',
            'phone' => ['required', 'string', 'max:20', 'regex:/^[+\\d\\s\\-\\(\\)]{7,20}$/'],
        ]);

        try {
            $cita = Citas::reservar([
                'name_cliente' => $data['name'],
                'email_cliente' => $data['email'],
                'phone_cliente' => $data['phone'],
                'servicio_id' => $data['servicio_id'],
                'fecha_cita' => $data['fecha_cita'],
                'hora_cita' => $data['hora_cita'],
            ]);
        } catch (QueryException $e) {
            // La unique (fecha, hora, slot_activo) saltó: otro
            // ganó la carrera por el mismo hueco.
            return back()
                ->withInput()
                ->withErrors(['hora_cita' => 'Ese turno ya fue reservado. Elige otra hora.']);
        }

        if (! $cita) {
            return back()
                ->withInput()
                ->withErrors(['hora_cita' => 'Ese turno ya fue reservado. Elige otra hora.']);
        }

        $cita->enviarConfirmacion();

        return view('reserva-confirmada', [
            'cita' => $cita->load('servicio'),
        ] + $cita->enlacesGestion());
    }

    /**
     * Cancelación por enlace: GET solo muestra la confirmación.
     * No cambia nada. El cambio real es POST
     * confirmarCancelacionPorEnlace() con @csrf.
     */
    public function cancelarPorEnlace(string $token)
    {
        $cita = Citas::where('cancelacion', $token)->firstOrFail();

        if ($cita->estado === EstadoCitas::Cancelado) {
            return view('reserva-cancelada', ['cita' => $cita, 'yaCancelada' => true]);
        }

        if (! $this->puedeCancelar($cita)) {
            return view('reserva-cancelada', ['cita' => $cita, 'yaCancelada' => false, 'noCancelada' => true]);
        }

        return view('reserva-cancelar-confirmar', ['cita' => $cita, 'token' => $token]);
    }

    /**
     * Cancela de verdad (POST con CSRF). Solo citas confirmadas
     * y futuras: una cita completada o pasada ya no se cancela.
     */
    public function confirmarCancelacionPorEnlace(Request $request, string $token)
    {
        $cita = Citas::where('cancelacion', $token)->firstOrFail();

        if ($cita->estado === EstadoCitas::Cancelado) {
            return view('reserva-cancelada', ['cita' => $cita, 'yaCancelada' => true]);
        }

        if (! $this->puedeCancelar($cita)) {
            return view('reserva-cancelada', ['cita' => $cita, 'yaCancelada' => false, 'noCancelada' => true]);
        }

        $cita->cancelar('Cancelada por el cliente desde el enlace');

        return view('reserva-cancelada', ['cita' => $cita, 'yaCancelada' => false]);
    }

    private function puedeCancelar(Citas $cita): bool
    {
        return $cita->estado === EstadoCitas::Confirmado
            && $this->citaEnFuturo($cita);
    }

    /**
     * Fecha y hora de inicio de la cita comparadas con el momento actual.
     * Una cita de hoy cuya hora ya pasó no está en el futuro.
     */
    private function citaEnFuturo(Citas $cita): bool
    {
        $inicio = Carbon::parse(
            Carbon::parse($cita->fecha_cita)->toDateString().' '.$cita->hora_cita
        );

        return $inicio->isFuture();
    }

    /**
     * Reprogramación por enlace (token único enviado en la confirmación).
     * GET /reprogramar-cita/{token}
     */
    public function reprogramarPorEnlace(string $token)
    {
        $cita = Citas::where('cancelacion', $token)->with('servicio')->firstOrFail();

        if ($this->puedeReprogramar($cita)) {
            return view('reserva-reprogramar', [
                'cita' => $cita,
                'token' => $token,
            ]);
        }

        return view('reserva-reprogramada', [
            'cita' => $cita,
            'noReprogramable' => true,
        ]);
    }

    /**
     * Aplica la reprogramación pedida desde el enlace.
     * POST /reprogramar-cita/{token}
     */
    public function actualizarPorEnlace(Request $request, string $token)
    {
        $cita = Citas::where('cancelacion', $token)->with('servicio')->firstOrFail();

        if (! $this->puedeReprogramar($cita)) {
            return back()->withErrors(['fecha_cita' => 'Esta cita ya no se puede reprogramar.']);
        }

        $data = $request->validate([
            'fecha_cita' => 'required|date|after_or_equal:today',
            'hora_cita' => 'required|date_format:H:i',
        ]);

        try {
            $ok = DB::transaction(function () use ($data, $cita) {
                // La propia cita no bloquea su turno actual.
                $ocupado = Citas::whereDate('fecha_cita', $data['fecha_cita'])
                    ->where('hora_cita', $data['hora_cita'])
                    ->where('estado', '!=', EstadoCitas::Cancelado->value)
                    ->where('id', '!=', $cita->id)
                    ->lockForUpdate()
                    ->exists();

                if ($ocupado) {
                    return false;
                }

                $cita->update([
                    'fecha_cita' => $data['fecha_cita'],
                    'hora_cita' => $data['hora_cita'],
                ]);

                // Rotar el token: los enlaces viejos (reviados,
                // en el historial o en correos antiguos) dejan de
                // valer; el correo nuevo lleva el token nuevo.
                $cita->cancelacion = Str::random(64);
                $cita->save();

                return true;
            });
        } catch (QueryException $e) {
            return back()
                ->withInput()
                ->withErrors(['hora_cita' => 'Ese turno ya fue reservado. Elige otra hora.']);
        }

        if (! $ok) {
            return back()
                ->withInput()
                ->withErrors(['hora_cita' => 'Ese turno ya fue reservado. Elige otra hora.']);
        }

        $enlaces = $cita->fresh()->enlacesGestion();

        $cita->enviarConfirmacion();

        return view('reserva-reprogramada', [
            'cita' => $cita->load('servicio'),
            'noReprogramable' => false,
        ] + $enlaces);
    }

    /**
     * Solo una cita confirmada y futura (fecha y hora) se puede reprogramar.
     */
    private function puedeReprogramar(Citas $cita): bool
    {
        return $cita->estado === EstadoCitas::Confirmado
            && $this->citaEnFuturo($cita);
    }
}
