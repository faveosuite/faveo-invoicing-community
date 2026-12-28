<?php

declare(strict_types=1);

namespace App\License\Console\Commands;

use App\License\Models\License;
use App\Model\Product\Grant;
use App\Services\EntitlementService;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Proves the move to grants gives every license the same answer as before:
 *
 *  - lost:   linked to a plugin (license_plugins) but its feature isn't granted — the customer
 *            would lose the plugin. Must be 0.
 *  - gained: a plugin feature is granted with no link (e.g. a plan that bundles it) — shown for review.
 *
 * Usage: php artisan license:check-grants [--show=20]
 */
class CheckGrants extends Command
{
    protected $signature = 'license:check-grants {--show=20 : How many examples of each difference to print}';

    protected $description = 'Compare grants with plugin links for every license (must report 0 lost)';

    public function handle(EntitlementService $service): int
    {
        $features = DB::table('products as p')->join('entitlements as e', 'e.id', '=', 'p.unlocks_entitlement_id')->pluck('e.code', 'p.id');
        $pluginOf = $features->flip();
        $show = (int) $this->option('show');
        $checked = 0;
        $lost = [];
        $gained = [];

        License::chunkById(500, function ($licenses) use ($service, $features, $pluginOf, &$checked, &$lost, &$gained): void {
            $ids = $licenses->modelKeys();
            $links = DB::table('license_plugins')->whereIn('license_id', $ids)->get(['license_id', 'product_id'])->groupBy('license_id');
            $withGrants = Grant::whereIn('license_id', $ids)->where('source', '!=', Grant::DATE)->distinct()->pluck('license_id')->flip();

            foreach ($licenses as $license) {
                $checked++;
                $linked = collect($links[$license->id] ?? [])->pluck('product_id')->all();
                if ($linked === [] && ! isset($withGrants[$license->id])) {
                    continue;
                }
                $granted = array_keys(array_filter($service->resolve($license), fn ($value): bool => $value === true));
                array_push($lost, ...$this->lost($license, $linked, $granted, $features));
                array_push($gained, ...$this->gained($license, $linked, $granted, $pluginOf));
            }
        });

        $this->info("Licenses checked: {$checked}");
        $this->report('Lost (must be 0)', $lost, $show, 'error');
        $this->report('Gained (review)', $gained, $show, 'warn');

        return $lost === [] ? self::SUCCESS : self::FAILURE;
    }

    /**
     * The linked plugins whose feature the license doesn't have.
     *
     * @param  array<int, mixed>  $linked  plugin product ids
     * @param  list<string>  $granted  feature codes that are on
     * @param  Collection<int, string>  $features  plugin product id => its feature code
     * @return list<string>
     */
    private function lost(License $license, array $linked, array $granted, Collection $features): array
    {
        $lines = [];
        foreach ($linked as $pluginId) {
            $code = $features[$pluginId] ?? null;
            if ($code === null || ! in_array($code, $granted, true)) {
                $lines[] = "license {$license->id} ({$license->license_code}): plugin {$pluginId} ".($code === null ? 'has no feature' : "feature {$code} not granted");
            }
        }

        return $lines;
    }

    /**
     * The plugin features the license has without a link.
     *
     * @param  array<int, mixed>  $linked  plugin product ids
     * @param  list<string>  $granted  feature codes that are on
     * @param  Collection<string, int>  $pluginOf  feature code => its plugin product id
     * @return list<string>
     */
    private function gained(License $license, array $linked, array $granted, Collection $pluginOf): array
    {
        $lines = [];
        foreach (array_intersect($granted, $pluginOf->keys()->all()) as $code) {
            if (! in_array($pluginOf[$code], $linked)) {
                $lines[] = "license {$license->id} ({$license->license_code}): {$code} granted, no link";
            }
        }

        return $lines;
    }

    /** @param list<string> $lines */
    private function report(string $title, array $lines, int $show, string $style): void
    {
        $this->line($title.': '.count($lines));
        foreach (array_slice($lines, 0, $show) as $line) {
            $this->{$style}("  {$line}");
        }
    }
}
