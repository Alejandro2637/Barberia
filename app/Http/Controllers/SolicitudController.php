<?php

namespace App\Http\Controllers;

use App\Http\Requests\CitaRequest;
use App\Models\Citas;
use App\Models\Servicio;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class SolicitudController extends Controller
{
    /**
     * Cita desde el formulario clásico de la portada.
     * La creación y el correo viven en el modelo Citas para no
     * duplicar la lógica con ReservaController.
     */
    public function store(CitaRequest $request)
    {
        $servicioId = Servicio::desdeTexto($request->service)?->id;

        if (! $servicioId) {
            return back()
                ->withInput()
                ->withErrors(['service' => 'Elige un servicio válido.']);
        }

        try {
            $cita = Citas::reservar([
                'name_cliente' => $request->name,
                'email_cliente' => $request->email,
                'phone_cliente' => $request->phone,
                'servicio_id' => $servicioId,
                'fecha_cita' => $request->fecha_cita,
                'hora_cita' => $request->hora_cita,
            ]);
        } catch (QueryException $e) {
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

        return back()->with('succes', 'cita registrada, revisa tu correo');
    }

    public function completar(Citas $cita)
    {
        // Defensa en profundidad: la ruta ya exige 'barber',
        // pero el método no confía solo en la ruta (IDOR).
        abort_unless(auth()->user()?->isBarber(), 403);
        $cita->completar();
        Log::info('Barbero completó cita', ['user_id' => auth()->id(), 'cita_id' => $cita->id]);

        return back()->with('succes', 'cita completada');
    }

    public function cancelar(Citas $cita, Request $request)
    {
        abort_unless(auth()->user()?->isBarber(), 403);

        $data = $request->validate([
            'motivo' => 'nullable|string|max:255',
        ]);

        $cita->cancelar($data['motivo'] ?? null);
        Log::info('Barbero canceló cita', ['user_id' => auth()->id(), 'cita_id' => $cita->id]);

        return back()->with('succes', 'cita cancelada');
    }
}
