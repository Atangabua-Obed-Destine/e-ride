<?php

namespace Modules\ZoneManagement\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Auth;
use Modules\ZoneManagement\Entities\Zone;
use Modules\ZoneManagement\Lib\Cities;

class ZoneStoreUpdateRequest extends FormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array
     */
    public function rules()
    {
        $id = $this->id;
        return [
            'name' => 'required|max:191|unique:zones,name,'.$id,
            'coordinates' => ['required', 'string', function ($attribute, $value, $fail) use ($id) {
                $ring = self::ring((string)$value);
                if (count($ring) < 3) {
                    $fail(translate('Draw the area on the map: at least three corners.'));
                    return;
                }
                // Two areas over each other: a ride there could be priced by either.
                $over = Cities::overlap([...$ring, $ring[0]], $id ? (string)$id : null);
                if ($over && $over['share'] > 0.03) {
                    $fail(translate(key: 'This area covers part of "{name}". Areas must not lie over each other.', replace: ['name' => $over['name']]));
                }
            }],
            // The city this area is for (Lib\Cities); optional, so areas can still be drawn first.
            'city_id' => 'nullable|integer|exists:cities,id',
        ];
    }

    /** "(lat, lng),(lat, lng)" from the map, as [[lat, lng], ...]; what is not a point is left out. */
    public static function ring(string $text): array
    {
        preg_match_all('/\(?\s*(-?\d+(?:\.\d+)?)\s*,\s*(-?\d+(?:\.\d+)?)\s*\)?/', $text, $m, PREG_SET_ORDER);
        return array_values(array_filter(array_map(fn($p) => [(float)$p[1], (float)$p[2]], $m), fn($p) => abs($p[0]) <= 90 && abs($p[1]) <= 180));
    }

    /** A deleted area no longer keeps its name to itself. */
    protected function prepareForValidation(): void
    {
        $old = $this->name ? Zone::onlyTrashed()->where('name', $this->name)->first() : null;
        $old?->forceFill(['name' => mb_substr($old->name, 0, 160) . ' (deleted ' . $old->deleted_at?->format('Y-m-d H:i') . ')'])->saveQuietly();
    }

    /**
     * Determine if the user is authorized to make this request.
     *
     * @return bool
     */
    public function authorize()
    {
        return Auth::check();
    }
}
