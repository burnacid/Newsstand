<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Free-form dashboard layout: each widget has a place (x, y) and a size (w, h) on a 12-column grid,
 * replacing size (normal / wide / full). Existing dashboards keep their order and widths:
 * normal = 4 columns, wide = 8, full = 12, laid out row by row.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dashboard_widgets', function (Blueprint $table) {
            $table->unsignedTinyInteger('x')->default(0)->after('size');
            $table->unsignedSmallInteger('y')->default(0)->after('x');
            $table->unsignedTinyInteger('w')->default(4)->after('y');
            $table->unsignedTinyInteger('h')->default(6)->after('w');
        });

        $widths = ['normal' => 4, 'wide' => 8, 'full' => 12];

        DB::table('dashboard_widgets')->orderBy('dashboard_id')->orderBy('position')->orderBy('id')
            ->get(['id', 'dashboard_id', 'size'])
            ->groupBy('dashboard_id')
            ->each(function ($widgets) use ($widths) {
                [$x, $y] = [0, 0];

                foreach ($widgets as $widget) {
                    $w = $widths[$widget->size] ?? 4;

                    if ($x + $w > 12) {
                        [$x, $y] = [0, $y + 6];
                    }

                    DB::table('dashboard_widgets')->where('id', $widget->id)->update(['x' => $x, 'y' => $y, 'w' => $w, 'h' => 6]);
                    $x += $w;
                }
            });

        Schema::table('dashboard_widgets', function (Blueprint $table) {
            $table->dropColumn('size');
        });
    }

    public function down(): void
    {
        Schema::table('dashboard_widgets', function (Blueprint $table) {
            $table->string('size', 10)->default('normal')->after('config');
        });

        DB::table('dashboard_widgets')->where('w', '>=', 12)->update(['size' => 'full']);
        DB::table('dashboard_widgets')->where('w', '>=', 7)->where('w', '<', 12)->update(['size' => 'wide']);

        Schema::table('dashboard_widgets', function (Blueprint $table) {
            $table->dropColumn(['x', 'y', 'w', 'h']);
        });
    }
};
