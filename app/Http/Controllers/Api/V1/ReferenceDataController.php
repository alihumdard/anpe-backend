<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\ContractType;
use App\Models\QualificationLevel;
use App\Models\Sector;
use App\Models\Skill;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use App\Services\AuditTrail;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Administration of the reference lists — §15.1 (M2).
 *
 * These lists drive the filters and the forms across the platform, so the
 * administrator can extend them without a developer. An entry already in
 * use is never deleted: the records that point at it would lose their
 * meaning, and §7.2 keeps history rather than discarding it.
 */
class ReferenceDataController extends Controller
{
    /**
     * The lists, with the columns each one stores and the rows that would
     * be orphaned by deleting an entry.
     */
    private const LISTS = [
        'sectors' => [
            'model' => Sector::class,
            'order' => 'nom',
            'used_by' => [
                ['table' => 'job_offers', 'column' => 'sector_id'],
                ['table' => 'job_seekers', 'column' => 'sector_id'],
                ['table' => 'employers', 'column' => 'sector_id'],
                ['table' => 'skills', 'column' => 'sector_id'],
            ],
        ],
        'skills' => [
            'model' => Skill::class,
            'order' => 'nom',
            'used_by' => [
                ['table' => 'job_offer_skills', 'column' => 'skill_id'],
                ['table' => 'cv_skills', 'column' => 'skill_id'],
            ],
        ],
        'qualification-levels' => [
            'model' => QualificationLevel::class,
            'order' => 'rang',
            'used_by' => [
                ['table' => 'job_offers', 'column' => 'qualification_level_id'],
                ['table' => 'job_seekers', 'column' => 'qualification_level_id'],
            ],
        ],
        'contract-types' => [
            'model' => ContractType::class,
            'order' => 'nom',
            'used_by' => [
                ['table' => 'job_offers', 'column' => 'contract_type_id'],
            ],
        ],
    ];

    public function index(string $list): JsonResponse
    {
        $config = $this->config($list);

        $rows = $config['model']::orderBy($config['order'])->get();

        return response()->json([
            'data' => $rows->map(fn (Model $row) => $this->present($list, $row))->all(),
        ]);
    }

    public function store(Request $request, string $list): JsonResponse
    {
        $config = $this->config($list);

        $entry = $config['model']::create(
            $request->validate($this->rules($list))
        );

        // These lists feed every filter and form on the platform, so a
        // change to one is an administrative act like any other.
        AuditTrail::record(
            $request,
            action: 'referentiel.creation',
            module: 'administration',
            entite: $list . '/' . $entry->getKey(),
            apres: $this->present($list, $entry),
            criticite: AuditTrail::MEDIUM,
        );

        return response()->json(['data' => $this->present($list, $entry)], 201);
    }

    public function update(Request $request, string $list, string $id): JsonResponse
    {
        $config = $this->config($list);
        $entry = $config['model']::findOrFail($id);

        $rules = array_map(
            fn (array $rule) => array_merge(['sometimes'], $rule),
            $this->rules($list, (int) $entry->getKey()),
        );

        $avant = $this->present($list, $entry);
        $entry->update($request->validate($rules));

        AuditTrail::record(
            $request,
            action: 'referentiel.modification',
            module: 'administration',
            entite: $list . '/' . $entry->getKey(),
            avant: $avant,
            apres: $this->present($list, $entry->fresh()),
            criticite: AuditTrail::MEDIUM,
        );

        return response()->json(['data' => $this->present($list, $entry)]);
    }

    public function destroy(Request $request, string $list, string $id): JsonResponse
    {
        $config = $this->config($list);
        $entry = $config['model']::findOrFail($id);

        $used = $this->usageCount($config, (int) $entry->getKey());

        // Removing a sector that offers and profiles still carry would leave
        // those records pointing at nothing, so the entry stays.
        abort_if($used > 0, 422,
            "Cette entree est utilisee par {$used} enregistrement(s) et ne peut pas etre supprimee.");

        $avant = $this->present($list, $entry);
        $entry->delete();

        AuditTrail::record(
            $request,
            action: 'referentiel.suppression',
            module: 'administration',
            entite: $list . '/' . $id,
            avant: $avant,
            criticite: AuditTrail::HIGH,
        );

        return response()->json(null, 204);
    }

    /** @return array{model: class-string<Model>, order: string, used_by: array<int, array{table: string, column: string}>} */
    private function config(string $list): array
    {
        abort_unless(isset(self::LISTS[$list]), 404, 'Referentiel inconnu.');

        return self::LISTS[$list];
    }

    /**
     * @param array{used_by: array<int, array{table: string, column: string}>} $config
     */
    private function usageCount(array $config, int $id): int
    {
        $total = 0;

        foreach ($config['used_by'] as $use) {
            $total += DB::table($use['table'])->where($use['column'], $id)->count();
        }

        return $total;
    }

    /** @return array<string, array<int, mixed>> */
    private function rules(string $list, ?int $ignore = null): array
    {
        $table = match ($list) {
            'sectors' => 'sectors',
            'skills' => 'skills',
            'qualification-levels' => 'qualification_levels',
            default => 'contract_types',
        };

        // A skill is identified by its name; the others carry a code.
        if ($list === 'skills') {
            return [
                'nom' => ['required', 'string', 'max:255',
                    Rule::unique($table, 'nom')->ignore($ignore)],
                'sector_id' => ['nullable', 'integer', 'exists:sectors,id'],
            ];
        }

        $rules = [
            'code' => ['required', 'string', 'max:64', 'regex:/^[a-z0-9_]+$/',
                Rule::unique($table, 'code')->ignore($ignore)],
            'nom' => ['required', 'string', 'max:255'],
        ];

        if ($list === 'qualification-levels') {
            $rules['rang'] = ['required', 'integer', 'min:1', 'max:100'];
        }

        return $rules;
    }

    /** @return array<string, mixed> */
    private function present(string $list, Model $row): array
    {
        $config = self::LISTS[$list];

        return collect($row->toArray())
            ->except(['created_at', 'updated_at'])
            ->merge([
                'id' => (string) $row->getKey(),
                // So the screen can grey out the delete action rather than
                // offering one that will be refused.
                'utilisations' => $this->usageCount($config, (int) $row->getKey()),
            ])
            ->all();
    }
}
