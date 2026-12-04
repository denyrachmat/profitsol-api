<?php

namespace App\Services\TICKETING;

use App\Models\TICKETING\TicketSeq;
use Illuminate\Support\Facades\DB;

class TicketNumberService
{
    public function next(): string
    {
        $year = (int) now()->format('Y');

        return DB::connection('sqlsrv_kanban')->transaction(function () use ($year) {
            $sequence = TicketSeq::where('tktseq_year', $year)
                ->lockForUpdate()
                ->first();

            if (!$sequence) {
                $sequence = TicketSeq::create([
                    'tktseq_year' => $year,
                    'tktseq_last' => 0,
                ]);
            }

            $sequence->tktseq_last = (int) $sequence->tktseq_last + 1;
            $sequence->save();

            return sprintf('TKT-%d-%06d', $year, $sequence->tktseq_last);
        });
    }
}
