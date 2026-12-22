<?php

use App\Model\Organization\OrganizationExternalRef;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * External links are now released when their organisation is deleted, and the spellings of one
 * system ("faveo_helpdesk", "faveo-helpdesk") are stored under its canonical id ("faveo"). This
 * brings existing rows in line:
 *  - links still held by deleted organisations are removed, so those external records can be
 *    linked again;
 *  - alias rows move to the canonical id. Where that would give one organisation two links to the
 *    system, or one external record two organisations, the link made first is kept and the later
 *    ones (which the old checks let through) are removed.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('organization_external_refs') || ! Schema::hasTable('organizations')) {
            return;
        }

        DB::table('organization_external_refs')
            ->whereNotIn('organization_id', DB::table('organizations')->whereNull('deleted_at')->select('id'))
            ->delete();

        $spellings = [];
        foreach (OrganizationExternalRef::SYSTEM_ALIASES as $alias => $canonical) {
            $spellings[$canonical] ??= [$canonical];
            $spellings[$canonical][] = $alias;
        }

        foreach ($spellings as $canonical => $systems) {
            $this->settleSystem((string) $canonical, $systems);
        }
    }

    /**
     * Moves one system's alias rows to its canonical id, keeping the link made first where two
     * would clash.
     *
     * @param  list<string>  $systems  the canonical id and its aliases
     */
    private function settleSystem(string $canonical, array $systems): void
    {
        $rows = DB::table('organization_external_refs')->whereIn('system', $systems)
            ->orderBy('created_at')->orderBy('id')
            ->get(['id', 'organization_id', 'system', 'external_id']);

        $organizations = [];
        $externalIds = [];
        $remove = [];
        $rename = [];
        foreach ($rows as $row) {
            if (isset($organizations[$row->organization_id]) || isset($externalIds[(string) $row->external_id])) {
                $remove[] = $row->id;

                continue;
            }
            $organizations[$row->organization_id] = true;
            $externalIds[(string) $row->external_id] = true;
            if ($row->system !== $canonical) {
                $rename[] = $row->id;
            }
        }

        foreach (array_chunk($remove, 500) as $chunk) {
            DB::table('organization_external_refs')->whereIn('id', $chunk)->delete();
        }
        foreach (array_chunk($rename, 500) as $chunk) {
            DB::table('organization_external_refs')->whereIn('id', $chunk)->update(['system' => $canonical]);
        }
    }

    public function down(): void
    {
        // Nothing to undo: the removed links pointed at deleted organisations or duplicated a link.
    }
};
