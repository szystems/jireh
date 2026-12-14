<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Carbon\Carbon;

class Venta extends Model
{
    use HasFactory;

    /**
     * Departamentos de una factura. El valor guardado no cambia para
     * Car Wash y CDS, así las ventas ya registradas siguen filtrando igual.
     * No son tipos de comisión: mecánico, car wash y meta se calculan aparte.
     */
    public const DEPARTAMENTOS = [
        'Car Wash' => 'Car Wash',
        'CDS' => 'Centro de Servicios (CDS)',
        'Autos' => 'Autos',
        'Accesorios' => 'Accesorios',
        'Pintura Automotriz' => 'Pintura automotriz',
    ];

    /**
     * Lista activa para formularios y reportes.
     * Si la tabla aún no existe, usa la lista fija original.
     */
    public static function departamentosActivos(): array
    {
        if (!Schema::hasTable('departamentos')) {
            return self::DEPARTAMENTOS;
        }

        $filas = Departamento::activos()->get();
        if ($filas->isEmpty()) {
            return self::DEPARTAMENTOS;
        }

        $lista = [];
        foreach ($filas as $fila) {
            $lista[$fila->nombre] = $fila->etiqueta ?: $fila->nombre;
        }

        return $lista;
    }

    public static function mapaEtiquetas(): array
    {
        static $mapa = null;
        if ($mapa !== null) {
            return $mapa;
        }

        $mapa = self::DEPARTAMENTOS;
        if (Schema::hasTable('departamentos')) {
            foreach (Departamento::orderBy('orden')->orderBy('nombre')->get() as $fila) {
                $mapa[$fila->nombre] = $fila->etiqueta ?: $fila->nombre;
            }
        }

        return $mapa;
    }

    public static function etiquetaDepartamento(?string $valor): string
    {
        if ($valor === null || $valor === '') {
            return 'Sin departamento';
        }

        $mapa = self::mapaEtiquetas();

        return $mapa[$valor] ?? $valor;
    }

    /**
     * @return array<int, string|\Illuminate\Validation\Rules\In>
     */
    public static function reglaDepartamento(?string $valorActual = null): array
    {
        $nombres = array_keys(self::departamentosActivos());
        if ($valorActual !== null && $valorActual !== '' && !in_array($valorActual, $nombres, true)) {
            $nombres[] = $valorActual;
        }

        return ['required', Rule::in($nombres)];
    }

    protected $fillable = [
        'cliente_id',
        'vehiculo_id',
        'numero_factura',
        'fecha',
        'tipo_venta',
        'usuario_id',
        'estado',
        'estado_pago'
    ];

    protected $casts = [
        'estado' => 'boolean',
        'fecha' => 'date',
    ];

    public function cliente()
    {
        return $this->belongsTo(Cliente::class);
    }

    public function vehiculo()
    {
        return $this->belongsTo(Vehiculo::class);
    }

    /**
     * Relación con el usuario (vendedor) que realizó la venta.
     * Esta relación usa usuario_id que está en fillable.
     */
    public function usuario()
    {
        return $this->belongsTo(User::class, 'usuario_id');
    }

    public function detalleVentas()
    {
        return $this->hasMany(DetalleVenta::class);
    }

    /**
     * Cantidad y nombre de cada producto o servicio de esta factura.
     * Una factura puede traer varios; el total de la venta sigue siendo uno.
     *
     * @return array<int, string>
     */
    public function lineasProductosVendidos(): array
    {
        $lineas = [];

        foreach ($this->detalleVentas as $detalle) {
            $nombre = ($detalle->articulo && $detalle->articulo->nombre)
                ? $detalle->articulo->nombre
                : 'Producto no disponible';
            $lineas[] = self::textoCantidad($detalle->cantidad).' '.$nombre;
        }

        return $lineas;
    }

    public function textoProductosVendidos(string $separador = ', '): string
    {
        $lineas = $this->lineasProductosVendidos();

        return $lineas === [] ? 'Sin detalle' : implode($separador, $lineas);
    }

    /**
     * Suma, por nombre, lo vendido en facturas activas.
     * Las canceladas siguen viéndose en el listado, pero no entran en este total.
     *
     * @param iterable<Venta> $ventas
     * @return array<int, array{nombre: string, cantidad: float, total: float}>
     */
    public static function resumenProductosVendidos($ventas): array
    {
        $agrupado = [];

        foreach ($ventas as $venta) {
            if (!$venta->estado) {
                continue;
            }

            foreach ($venta->detalleVentas as $detalle) {
                $nombre = ($detalle->articulo && $detalle->articulo->nombre)
                    ? $detalle->articulo->nombre
                    : 'Producto no disponible';

                if (!isset($agrupado[$nombre])) {
                    $agrupado[$nombre] = [
                        'nombre' => $nombre,
                        'cantidad' => 0.0,
                        'total' => 0.0,
                    ];
                }

                $agrupado[$nombre]['cantidad'] += (float) $detalle->cantidad;
                $agrupado[$nombre]['total'] += (float) $detalle->sub_total;
            }
        }

        $filas = array_values($agrupado);
        usort($filas, function ($a, $b) {
            return strcasecmp($a['nombre'], $b['nombre']);
        });

        return $filas;
    }

    public static function textoCantidad($cantidad): string
    {
        $numero = (float) $cantidad;

        if (abs($numero - round($numero)) < 0.0001) {
            return (string) (int) round($numero);
        }

        return rtrim(rtrim(number_format($numero, 2, '.', ''), '0'), '.');
    }

    /**
     * Accessor para calcular el total de la venta
     */
    public function getTotalAttribute()
    {
        return $this->detalleVentas->sum('sub_total');
    }

    /**
     * Obtiene los pagos asociados a esta venta.
     */
    public function pagos()
    {
        return $this->hasMany(Pago::class);
    }

    /**
     * Verifica si la venta tiene impuestos aplicados
     */
    public function getTieneImpuestosAttribute()
    {
        return $this->detalleVentas->where('porcentaje_impuestos', '>', 0)->count() > 0;
    }

    /**
     * Verifica si todos los detalles de la venta están sin impuestos
     */
    public function getSinImpuestosAttribute()
    {
        $totalDetalles = $this->detalleVentas->count();
        return $totalDetalles > 0 && $this->detalleVentas->where('porcentaje_impuestos', 0)->count() === $totalDetalles;
    }

    /**
     * Determina el estado predominante de impuestos (para edición)
     */
    public function getEstadoPredominanteImpuestosAttribute()
    {
        $totalDetalles = $this->detalleVentas->count();
        $detallesConImpuestos = $this->detalleVentas->where('porcentaje_impuestos', '>', 0)->count();
        return $detallesConImpuestos > ($totalDetalles / 2);
    }

    /**
     * Alias de usuario() para compatibilidad.
     * Esta relación usa el mismo campo que usuario().
     */
    public function user()
    {
        return $this->belongsTo(User::class, 'usuario_id');
    }

    /**
     * Alias adicional para compatibilidad si se usa 'vendedor'.
     * Esta relación usa el mismo campo que usuario().
     */
    public function vendedor()
    {
        return $this->belongsTo(User::class, 'usuario_id');
    }

    /**
     * Relación con comisiones directas de la venta
     */
    public function comisiones()
    {
        return $this->hasMany(Comision::class);
    }

    /**
     * Genera todas las comisiones para esta venta
     */
    public function generarComisiones()
    {
        // Generar comisiones para mecánicos y lavadores
        foreach ($this->detalleVentas as $detalle) {
            // Comisión para mecánico si aplica
            $detalle->generarComisionMecanico();

            // Comisiones para lavadores si hay asignados
            $detalle->generarComisionesCarwash();
        }

        // Comisión para el vendedor basada en metas
        $this->generarComisionVendedor();

        return true;
    }

    /**
     * Genera la comisión para el vendedor según sus metas
     * Ahora evalúa cada meta según su tipo específico (mensual, semestral, anual)
     */
    public function generarComisionVendedor()
    {
        // Solo si hay un vendedor asignado
        if (!$this->usuario_id) return null;

        $fechaActual = Carbon::now();
        $usuario = $this->usuario;
        if (!$usuario) return null;

        // Obtener todas las metas activas para evaluar
        $todasLasMetas = MetaVenta::where('estado', 1)->orderBy('monto_minimo')->get();
        
        $comisionesCreadas = collect();
        
        // Evaluar cada meta según su tipo específico
        foreach ($todasLasMetas as $meta) {
            // Calcular ventas según el tipo de meta específico
            $ventasParaMeta = $this->calcularVentasSegunTipoMeta($usuario, $meta, $fechaActual);
            
            // Verificar si alcanza esta meta
            if ($ventasParaMeta >= $meta->monto_minimo) {
                // Determinar el período de la meta para verificar duplicados
                $fechasPeriodo = $this->obtenerFechasPorTipoMeta($meta, $fechaActual);
                
                // Verificar si ya existe una comisión para esta meta en este período
                $comisionExistente = Comision::where([
                    'commissionable_id' => $this->usuario_id,
                    'commissionable_type' => 'App\Models\User',
                    'tipo_comision' => 'meta_venta'
                ])
                ->whereBetween('fecha_calculo', [$fechasPeriodo['inicio'], $fechasPeriodo['fin']])
                ->first();

                // Calcular comisión según el porcentaje de la meta
                $montoComision = $meta->calcularComision($ventasParaMeta);
                
                if ($comisionExistente && $montoComision > 0) {
                    // Actualizar comisión existente
                    $comisionExistente->update([
                        'monto' => $montoComision,
                        'porcentaje' => $meta->porcentaje_comision,
                        'observaciones' => "Comisión por meta {$meta->nombre}: Q{$meta->monto_minimo}" . 
                                         ($meta->monto_maximo ? " - Q{$meta->monto_maximo}" : " - Sin límite") .
                                         " | Total vendido: Q" . number_format($ventasParaMeta, 2)
                    ]);
                    
                    $comisionesCreadas->push($comisionExistente);
                    
                } elseif (!$comisionExistente && $montoComision > 0) {
                    // Crear nueva comisión
                    $nuevaComision = Comision::create([
                        'commissionable_id' => $this->usuario_id,
                        'commissionable_type' => 'App\Models\User',
                        'tipo_comision' => 'meta_venta',
                        'monto' => $montoComision,
                        'porcentaje' => $meta->porcentaje_comision,
                        'venta_id' => $this->id,
                        'fecha_calculo' => now(),
                        'estado' => 'pendiente',
                        'observaciones' => "Comisión por meta {$meta->nombre}: Q{$meta->monto_minimo}" . 
                                         ($meta->monto_maximo ? " - Q{$meta->monto_maximo}" : " - Sin límite") .
                                         " | Total vendido: Q" . number_format($ventasParaMeta, 2)
                    ]);
                    
                    $comisionesCreadas->push($nuevaComision);
                }
            }
        }
        
        return $comisionesCreadas;
    }

    /**
     * Calcular ventas de un trabajador según el tipo específico de meta
     * (Reutiliza la lógica del ReporteMetasController)
     */
    private function calcularVentasSegunTipoMeta($usuario, $meta, $fechaActual)
    {
        $fechasPeriodo = $this->obtenerFechasPorTipoMeta($meta, $fechaActual);
        
        // Calcular ventas del período específico de esta meta
        $ventas = $usuario->ventas()
            ->whereBetween('fecha', [$fechasPeriodo['inicio'], $fechasPeriodo['fin']])
            ->where('estado', 1)
            ->with('detalleVentas')
            ->get();
            
        return $ventas->sum(function($venta) {
            return $venta->detalleVentas->sum('sub_total');
        });
    }

    /**
     * Obtener fechas de inicio y fin según el tipo de meta
     */
    private function obtenerFechasPorTipoMeta($meta, $fechaActual)
    {
        // Determinar el período según el tipo de meta
        $tipoMeta = strtolower($meta->nombre);
        
        if (strpos($tipoMeta, 'mensual') !== false || strpos($tipoMeta, 'mes') !== false) {
            // Meta mensual: ventas del mes actual
            return [
                'inicio' => $fechaActual->copy()->startOfMonth(),
                'fin' => $fechaActual->copy()->endOfMonth()
            ];
        } elseif (strpos($tipoMeta, 'semestral') !== false || strpos($tipoMeta, 'semestre') !== false) {
            // Meta semestral: ventas del semestre actual
            $mes = $fechaActual->month;
            if ($mes <= 6) {
                return [
                    'inicio' => $fechaActual->copy()->startOfYear(),
                    'fin' => $fechaActual->copy()->month(6)->endOfMonth()
                ];
            } else {
                return [
                    'inicio' => $fechaActual->copy()->month(7)->startOfMonth(),
                    'fin' => $fechaActual->copy()->endOfYear()
                ];
            }
        } elseif (strpos($tipoMeta, 'anual') !== false || strpos($tipoMeta, 'año') !== false) {
            // Meta anual: ventas del año actual
            return [
                'inicio' => $fechaActual->copy()->startOfYear(),
                'fin' => $fechaActual->copy()->endOfYear()
            ];
        } else {
            // Por defecto, usar el período mensual
            return [
                'inicio' => $fechaActual->copy()->startOfMonth(),
                'fin' => $fechaActual->copy()->endOfMonth()
            ];
        }
    }
}
