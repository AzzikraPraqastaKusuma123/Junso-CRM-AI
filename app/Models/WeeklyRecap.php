<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['week_start', 'week_end', 'summary', 'facts', 'engine'])]
class WeeklyRecap extends Model
{
    protected function casts(): array
    {
        return [
            'week_start' => 'date',
            'week_end' => 'date',
            'facts' => 'array',
        ];
    }

    public function label(): string
    {
        $start = $this->week_start->locale('id');
        $end = $this->week_end->locale('id');

        return $start->month === $end->month
            ? $start->format('j').'–'.$end->translatedFormat('j F Y')
            : $start->translatedFormat('j M').' – '.$end->translatedFormat('j M Y');
    }
}
