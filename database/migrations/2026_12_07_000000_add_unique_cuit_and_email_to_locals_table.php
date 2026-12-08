<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * CU015 - Flujo alternativo 5B: no puede haber dos locales con el mismo CUIT o email.
 * Antes de crear los índices normaliza los CUIT existentes (solo dígitos), igual que
 * hace ahora el formulario de registro. local_registrations no lleva unique porque las
 * solicitudes rechazadas pueden repetirse (lo cubre StoreLocalRegistrationRequest).
 *
 * Si la base ya tiene locales duplicados (mismo CUIT una vez normalizado, o mismo
 * email sin distinguir mayúsculas), la migración aborta ANTES de modificar nada,
 * con un mensaje que lista los ids, para resolverlos a mano y volver a migrar.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->abortIfDuplicates();

        foreach (['locals', 'local_registrations'] as $table) {
            DB::table($table)->select('id', 'cuit')->orderBy('id')->each(function ($row) use ($table) {
                $normalized = self::normalizeCuit($row->cuit);

                if ($normalized !== $row->cuit) {
                    DB::table($table)->where('id', $row->id)->update(['cuit' => $normalized]);
                }
            });
        }

        Schema::table('locals', function (Blueprint $table) {
            $table->unique('cuit');
            $table->unique('email');
        });
    }

    public function down(): void
    {
        Schema::table('locals', function (Blueprint $table) {
            $table->dropUnique(['cuit']);
            $table->dropUnique(['email']);
        });
    }

    private static function normalizeCuit(?string $cuit): ?string
    {
        return $cuit === null ? null : preg_replace('/[\s.\-]+/', '', $cuit);
    }

    private function abortIfDuplicates(): void
    {
        $locals = DB::table('locals')->select('id', 'cuit', 'email')->orderBy('id')->get();

        $problems = [];

        $byCuit = $locals->filter(fn ($l) => filled($l->cuit))->groupBy(fn ($l) => self::normalizeCuit($l->cuit));
        foreach ($byCuit as $cuit => $group) {
            if ($group->count() > 1) {
                $problems[] = "CUIT {$cuit}: ids ".$group->pluck('id')->implode(', ');
            }
        }

        $byEmail = $locals->filter(fn ($l) => filled($l->email))->groupBy(fn ($l) => mb_strtolower(trim($l->email)));
        foreach ($byEmail as $email => $group) {
            if ($group->count() > 1) {
                $problems[] = "email {$email}: ids ".$group->pluck('id')->implode(', ');
            }
        }

        if ($problems !== []) {
            throw new RuntimeException(
                'No se pueden crear los índices únicos de locals: hay locales duplicados. '
                .'Unificalos o corregilos a mano (no se modificó ningún dato) y volvé a correr la migración. '
                .'Duplicados: '.implode('; ', $problems).'.'
            );
        }
    }
};
