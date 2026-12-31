<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class VisaNationality extends Model
{
    use HasFactory;
    protected  $table = 'visa_nationalities';
    public  $fillable = ["resort_id" ,"nationality", "amt"];

    /**
     * The deposit rate for an employee's nationality (Visa audit L6). An exact
     * name wins; otherwise a demonym/country prefix match (Indian <-> India) is
     * used only when exactly one rate matches, so "Niger" no longer picks
     * "Nigerien" or "Nigerian" at random. Null when none or ambiguous: HR then
     * adds a rate under the employee's own nationality name.
     */
    public static function rateFor(int $resortId, ?string $nationality): ?self
    {
        $n = strtolower(trim((string) $nationality));
        if ($n === '') {
            return null;
        }
        $rows = self::where('resort_id', $resortId)
            ->where(function ($q) use ($n) {
                $q->whereRaw('LOWER(TRIM(nationality)) = ?', [$n])
                  ->orWhereRaw("? LIKE CONCAT(LOWER(TRIM(nationality)), '%')", [$n])
                  ->orWhereRaw("LOWER(TRIM(nationality)) LIKE CONCAT(?, '%')", [$n]);
            })
            ->get();
        $exact = $rows->first(fn ($r) => strtolower(trim((string) $r->nationality)) === $n);
        if ($exact) {
            return $exact;
        }
        return $rows->count() === 1 ? $rows->first() : null;
    }
}
