<?php

namespace Tests\Unit;

use App\Models\Articulo;
use App\Models\Cliente;
use App\Models\Config;
use App\Models\DetalleVenta;
use App\Models\User;
use App\Models\Venta;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\View;
use Tests\TestCase;

class VentaProductosVendidosTest extends TestCase
{
    public function test_una_factura_lista_cada_producto_sin_partir_el_total()
    {
        $venta = $this->ventaCon([
            $this->detalle('Alfombra', 1, 80),
            $this->detalle('Aromatizante', 2, 30),
        ], true);

        $this->assertSame(['1 Alfombra', '2 Aromatizante'], $venta->lineasProductosVendidos());
        $this->assertSame('1 Alfombra, 2 Aromatizante', $venta->textoProductosVendidos());
        $this->assertEquals(110, $venta->total);
    }

    public function test_un_servicio_de_carwash_muestra_su_nombre_y_no_el_departamento()
    {
        $venta = $this->ventaCon([
            $this->detalle('Lavado por fuera', 1, 50),
            $this->detalle('Lustrado', 1.5, 40),
        ], true);

        $this->assertSame(
            '1 Lavado por fuera, 1.5 Lustrado',
            $venta->textoProductosVendidos()
        );
    }

    public function test_sin_articulo_o_sin_detalle_no_deja_la_linea_en_blanco()
    {
        $venta = $this->ventaCon([
            $this->detalle(null, 1, 10),
        ], true);
        $vacia = $this->ventaCon([], true);

        $this->assertSame(['1 Producto no disponible'], $venta->lineasProductosVendidos());
        $this->assertSame('Sin detalle', $vacia->textoProductosVendidos());
    }

    public function test_el_resumen_suma_activos_y_deja_fuera_la_cancelada()
    {
        $activa = $this->ventaCon([
            $this->detalle('Alfombra', 1, 80),
            $this->detalle('Completo', 1, 120),
        ], true);
        $otra = $this->ventaCon([
            $this->detalle('Alfombra', 2, 160),
        ], true);
        $cancelada = $this->ventaCon([
            $this->detalle('Alfombra', 9, 720),
        ], false);

        $resumen = Venta::resumenProductosVendidos([$activa, $otra, $cancelada]);

        $this->assertSame(['Alfombra', 'Completo'], array_column($resumen, 'nombre'));
        $this->assertEquals(3, $resumen[0]['cantidad']);
        $this->assertEquals(240, $resumen[0]['total']);
        $this->assertEquals(1, $resumen[1]['cantidad']);
        $this->assertEquals(120, $resumen[1]['total']);
    }

    public function test_el_pdf_muestra_el_producto_en_la_factura_y_en_el_resumen()
    {
        $usuario = new User();
        $usuario->name = 'Emilio';
        $usuario->role_as = 2;
        Auth::login($usuario);

        $venta = $this->ventaCon([
            $this->detalle('Alfombra', 1, 80),
        ], true);
        $venta->id = 7;
        $venta->fecha = '2026-12-14';
        $venta->numero_factura = 'F-14';
        $venta->tipo_venta = 'Accesorios';
        $venta->estado_pago = 'pagado';
        $venta->setRelation('cliente', new Cliente(['nombre' => 'Juan']));
        $venta->setRelation('usuario', $usuario);
        $venta->setRelation('vehiculo', null);

        $config = new Config();
        $config->logo = null;
        $config->nombre_negocio = 'JIREH';
        $config->currency_simbol = 'Q';
        $config->telefono = '555';

        $html = View::make('admin.venta.pdf', [
            'ventas' => collect([$venta]),
            'config' => $config,
            'filters' => [
                'fecha_desde' => '2026-12-14',
                'fecha_hasta' => '2026-12-14',
            ],
            'resumen' => [
                'total_tipos_pago' => [],
                'total_ventas' => 80,
                'total_pagos' => 80,
                'diferencia' => 0,
                'total_ganancia_neta' => 20,
                'total_ganancia_neta_con_iva' => 20,
                'cantidad_ventas' => 1,
                'productos_vendidos' => Venta::resumenProductosVendidos([$venta]),
            ],
        ])->render();

        $this->assertStringContainsString('Productos / servicios', $html);
        $this->assertStringContainsString('1 Alfombra', $html);
        $this->assertStringContainsString('Productos y servicios vendidos', $html);
        $this->assertSame(2, substr_count($html, 'colspan="9"'));
    }

    private function ventaCon(array $detalles, bool $activa): Venta
    {
        $venta = new Venta(['estado' => $activa]);
        $venta->setRelation('detalleVentas', collect($detalles));

        return $venta;
    }

    private function detalle(?string $nombre, $cantidad, $subTotal): DetalleVenta
    {
        $detalle = new DetalleVenta([
            'cantidad' => $cantidad,
            'sub_total' => $subTotal,
        ]);
        $detalle->setRelation('articulo', $nombre === null ? null : new Articulo(['nombre' => $nombre]));

        return $detalle;
    }
}
