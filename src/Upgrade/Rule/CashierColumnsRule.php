<?php

declare(strict_types=1);

namespace Gradus\Upgrade\Rule;

use Gradus\Upgrade\StepContext;

/**
 * Cashier renamed columns of its own tables, and its upgrade guide gives the migration: stripe_plan became stripe_price
 * and subscription_items got stripe_product (Cashier 13), subscriptions.name became type (Cashier 15). Databases made by
 * an older Cashier keep the old names, so its new code, and its own later migrations ("after('stripe_price')"), fail.
 * One migration of the app does what the guide says, each change only where the old column is still there: a database
 * made by the new migrations is left as it is.
 */
final class CashierColumnsRule implements CodeRule
{
    private const FILE = 'database/migrations/2024_01_01_000000_cashier_columns_after_upgrade.php';

    public function id(): string
    {
        return 'cashier-columns';
    }

    public function title(): string
    {
        return 'Cashier 13, 15: the migration its guide gives for the renamed columns (stripe_plan → stripe_price, name → type)';
    }

    public function appliesTo(StepContext $step): bool
    {
        return $step->packageReachesMajor('laravel/cashier', 13) || $step->packageReachesMajor('laravel/cashier', 15);
    }

    public function apply(string $projectPath, StepContext $step): RuleOutcome
    {
        if (!is_dir("{$projectPath}/database/migrations") || is_file("{$projectPath}/" . self::FILE)) {
            return new RuleOutcome();
        }
        file_put_contents("{$projectPath}/" . self::FILE, <<<'PHP'
            <?php

            use Illuminate\Database\Migrations\Migration;
            use Illuminate\Database\Schema\Blueprint;
            use Illuminate\Support\Facades\Schema;

            // Written by Gradus: the columns Cashier 13 and 15 renamed or added (their upgrade guides), on a database made by
            // an older Cashier. On one made by the new migrations, nothing to do.
            return new class extends Migration
            {
                public function up(): void
                {
                    if (Schema::hasColumn('subscriptions', 'stripe_plan')) {
                        Schema::table('subscriptions', fn (Blueprint $table) => $table->renameColumn('stripe_plan', 'stripe_price'));
                    }
                    if (Schema::hasColumn('subscriptions', 'name') && !Schema::hasColumn('subscriptions', 'type')) {
                        Schema::table('subscriptions', fn (Blueprint $table) => $table->renameColumn('name', 'type'));
                    }
                    if (Schema::hasColumn('subscription_items', 'stripe_plan')) {
                        Schema::table('subscription_items', fn (Blueprint $table) => $table->renameColumn('stripe_plan', 'stripe_price'));
                    }
                    if (Schema::hasTable('subscription_items') && !Schema::hasColumn('subscription_items', 'stripe_product')) {
                        Schema::table('subscription_items', fn (Blueprint $table) => $table->string('stripe_product')->nullable()->after('stripe_id'));
                    }
                }

                public function down(): void
                {
                    // The old names are of a Cashier the app no longer runs.
                }
            };

            PHP);
        $notes = ['The Cashier columns are renamed by ' . self::FILE . ': run it with the deploy (php artisan migrate). Code of the app that names stripe_plan, or a subscription\'s name column, needs the new names.'];
        foreach (PhpFiles::in($projectPath, ['app', 'resources/views', 'routes']) as $relative => $absolute) {
            if (str_contains((string) file_get_contents($absolute), 'stripe_plan')) {
                $notes[] = "{$relative} names stripe_plan, which Cashier now calls stripe_price.";
            }
        }

        return new RuleOutcome([self::FILE], $notes);
    }
}
