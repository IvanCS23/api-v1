<?php

namespace App\Services\Library;

use Carbon\CarbonInterface;

/**
 * Algoritmo de tips (sin personalizar, decisión del 2026-12-11):
 * rotación diaria determinista por usuario. Con la misma lista de tips, un usuario ve
 * los mismos tips todo el día y otros al día siguiente; usuarios distintos empiezan en
 * puntos distintos. No escribe nada en la BD.
 *
 * Toma $limit tips consecutivos (circular) desde un desplazamiento calculado con
 * crc32(usuario|fecha). Si hay menos tips que $limit, devuelve todos.
 */
class TipSelector
{
    /**
     * @template T
     *
     * @param  list<T>  $candidates  ordenados de forma estable (por id)
     * @return list<T>
     */
    public function pick(array $candidates, int $userId, CarbonInterface $day, int $limit): array
    {
        $count = count($candidates);
        $limit = max(0, $limit);

        if ($count === 0 || $limit === 0) {
            return [];
        }
        if ($limit >= $count) {
            return array_values($candidates);
        }

        $offset = crc32($userId.'|'.$day->toDateString()) % $count;
        $picked = [];
        for ($i = 0; $i < $limit; $i++) {
            $picked[] = $candidates[($offset + $i) % $count];
        }

        return $picked;
    }
}
