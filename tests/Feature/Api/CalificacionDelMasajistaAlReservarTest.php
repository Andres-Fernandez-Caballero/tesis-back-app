<?php

namespace Tests\Feature\Api;

use App\Models\Review;
use App\Models\Therapists\Availability;
use App\Models\Therapists\Therapist;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreaReservaPagada;
use Tests\TestCase;

/**
 * CU003/CU010 (cambio del 17/12/2026): al elegir masajista, el cliente ve el
 * promedio de estrellas de cada uno y cuántas calificaciones tiene. Solo cuentan
 * las reseñas en las que el cliente calificó al masajista (es opcional).
 */
class CalificacionDelMasajistaAlReservarTest extends TestCase
{
    use CreaReservaPagada;
    use RefreshDatabase;

    private Therapist $otro;

    protected function setUp(): void
    {
        parent::setUp();
        $this->crearEscenario();
        $this->travelTo('2026-12-14 08:00:00'); // lunes

        $this->otro = Therapist::create([
            'type' => 'MassageTherapist', 'local_id' => $this->local->id, 'user_id' => \App\Models\User::factory()->create()->id,
            'nombre' => 'Sin', 'apellido' => 'Reseñas', 'activo' => true,
        ]);

        foreach ([$this->therapist, $this->otro] as $masajista) {
            $masajista->especialidades()->attach($this->especialidad->id);
            Availability::create([
                'therapist_id' => $masajista->id, 'day_of_week' => [0, 1, 2, 3, 4, 5, 6, 7],
                'start_time' => '09:00', 'end_time' => '20:00',
            ]);
        }
    }

    private function resenia(?int $estrellasMasajista): void
    {
        $booking = $this->crearReserva('completed', now()->subDays(2)->setTime(10, 0));
        Review::create([
            'booking_id' => $booking->id, 'user_id' => $this->client->id, 'local_id' => $this->local->id,
            'therapist_id' => $this->therapist->id, 'local_score' => 3, 'therapist_score' => $estrellasMasajista,
        ]);
    }

    private function masajistas(): array
    {
        return $this->getJson("/api/v1/locals/{$this->local->id}/masajistas?date=2026-12-15&time=10:00")
            ->assertOk()
            ->json('data');
    }

    public function test_muestra_el_promedio_y_la_cantidad_de_calificaciones_del_masajista(): void
    {
        $this->resenia(4);
        $this->resenia(5);
        $this->resenia(5);
        $this->resenia(null); // calificó solo al local: no cuenta

        $masajista = collect($this->masajistas())->firstWhere('id', $this->therapist->id);

        $this->assertEqualsWithDelta(4.7, $masajista['avgScore'], 0.001);
        $this->assertSame(3, $masajista['reviewsCount']);
    }

    public function test_un_masajista_sin_calificaciones_devuelve_promedio_nulo_y_cero(): void
    {
        $masajista = collect($this->masajistas())->firstWhere('id', $this->otro->id);

        $this->assertNull($masajista['avgScore']);
        $this->assertSame(0, $masajista['reviewsCount']);
    }
}
