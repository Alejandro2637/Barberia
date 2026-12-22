<?php

namespace App\Models;

use App\Enums\EstadoCitas;
use App\Mail\CitaConfirmada;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Override;

class Citas extends Model
{
    use HasFactory;

    /**
     * Solo lo que el cliente puede aportar. `estado`, `cancelacion`,
     * `cancelado_at`, `user_id` y `slot_activo` NUNCA vienen del
     * request: los fija el servidor (ver boot / cancelar / store).
     */
    protected $fillable = [
        'name_cliente',
        'email_cliente',
        'phone_cliente',
        'fecha_cita',
        'hora_cita',
        'nota',
        'servicio_id',
    ];

    #[Override]
    protected function casts(): array
    {
        return [
            'fecha_cita' => 'date',
            // 'time' no es un cast válido de Eloquent (lanzaba
            // InvalidCastException al leer cualquier cita). Se deja
            // como texto 'HH:MM:SS' de la columna TIME.
            'estado' => EstadoCitas::class,
            'cancelado_at' => 'datetime',
        ];
    }

    #[Override]
    protected static function boot(): void
    {
        parent::boot();

        // Toda cita nueva ocupa su hueco: slot_activo = 'activo'.
        // Al cancelar se pone a NULL y el hueco queda libre
        // (ver la unique de la migración 2026_11_26_100001).
        static::creating(function (Citas $cita) {
            $cita->slot_activo = 'activo';
        });
    }

    protected $attributes = ['estado' => 'confirmado'];

    /**
     * Crea una cita si el hueco está libre.
     *
     * Anti-doble-reserva: check + create dentro de una transacción
     * con lockForUpdate sobre el hueco. La unique
     * (fecha, hora, slot_activo) es la segunda barrera. Devuelve null
     * si el hueco ya está ocupado; la QueryException de la unique
     * se deja pasar para que el controlador muestre el error.
     */
    public static function reservar(array $data): ?self
    {
        return DB::transaction(function () use ($data) {
            $ocupado = self::whereDate('fecha_cita', $data['fecha_cita'])
                ->where('hora_cita', $data['hora_cita'])
                ->where('estado', '!=', EstadoCitas::Cancelado->value)
                ->lockForUpdate()
                ->exists();

            if ($ocupado) {
                return null;
            }

            // 'cancelacion' no está en $fillable a propósito:
            // se asigna directo, nunca desde el request.
            $cita = new self([
                'name_cliente' => $data['name_cliente'],
                'email_cliente' => $data['email_cliente'],
                'phone_cliente' => $data['phone_cliente'],
                'servicio_id' => $data['servicio_id'],
                'fecha_cita' => $data['fecha_cita'],
                'hora_cita' => $data['hora_cita'],
            ]);
            $cita->cancelacion = Str::random(64);
            $cita->save();

            return $cita;
        });
    }

    /**
     * Enlaces personales de gestión de la cita (cancelar y reprogramar).
     */
    public function enlacesGestion(): array
    {
        return [
            'enlaceCancelacion' => route('citas.cancelar.enlace', ['token' => $this->cancelacion]),
            'enlaceReprogramar' => route('citas.reprogramar.enlace', ['token' => $this->cancelacion]),
        ];
    }

    /**
     * Envía la confirmación por correo con los enlaces de gestión.
     * Si el correo falla, la cita no se deshace: el error queda en el log.
     */
    public function enviarConfirmacion(): void
    {
        $enlaces = $this->enlacesGestion();

        try {
            Mail::to($this->email_cliente)->send(new CitaConfirmada(
                $this->load('servicio'),
                $enlaces['enlaceCancelacion'],
                $enlaces['enlaceReprogramar'],
            ));
        } catch (\Throwable $e) {
            Log::error('No se pudo enviar el correo de confirmación de la cita', [
                'cita_id' => $this->id,
                'email' => $this->email_cliente,
                'error' => $e->getMessage(),
            ]);
        }
    }

    public static function horarioDisponible($fecha, $hora, $exceptoId = null)
    {
        $q = self::whereDate('fecha_cita', $fecha)->where('hora_cita', $hora)->where('estado', '!=', EstadoCitas::Cancelado->value);
        if ($exceptoId) {
            $q->where('id', '!=', $exceptoId);
        }
        $existe = $q->exists();

        return ! $existe;
    }

    //cambiar estado a completado
    public function completar(): void
    {
        // forceFill: estado y slot_activo no están en $fillable
        // (no deben venir del request), pero el servidor sí los cambia.
        $this->forceFill([
            'estado' => EstadoCitas::Completado->value,
            'slot_activo' => 'activo',
        ])->save();
    }

    //cambiar estado a cancelado: libera el hueco.
    public function cancelar(string $motivo = null): void
    {
        $this->forceFill([
            'estado' => EstadoCitas::Cancelado->value,
            'nota' => $motivo,
            'cancelado_at' => now(),
            'slot_activo' => null,
        ])->save();
    }

    //cambiar estado a confirmado
    public function confirmar(): void
    {
        $this->forceFill([
            'estado' => EstadoCitas::Confirmado->value,
            'slot_activo' => 'activo',
        ])->save();
    }

    public function servicio(): BelongsTo
    {
        return $this->belongsTo(Servicio::class);
    }
}
