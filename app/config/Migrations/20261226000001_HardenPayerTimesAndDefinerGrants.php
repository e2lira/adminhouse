<?php
declare(strict_types=1);

use App\Database\RowLevelSecurity as Rls;
use Migrations\BaseMigration;

/**
 * Hardening from the security review of developments-units (slices 4a to 5c).
 *
 * 1. The payer times are stored in UTC whatever the `TimeZone` of the session: `unit_payer_changes.changed_at` and
 *    `units.modified` are `timestamp without time zone`, so the clock is converted explicitly. Both functions are
 *    replaced in place (same signature, owner, search_path, EXECUTE grants, errors; triggers untouched).
 * 2. The definer role loses what its functions do not use on `sections`, `units` and `occupancies`. Only
 *    `unit_set_payer` touches them: it reads `id`, `development_id` and `payer` of a unit and updates `payer` and
 *    `modified`. Foreign key checks run as the owner of the table, and trigger functions that only use NEW and OLD
 *    need no privilege. A new definer function has to be granted what it uses.
 *
 * `down()` restores the previous functions and grants.
 */
class HardenPayerTimesAndDefinerGrants extends BaseMigration
{
    private const TABLES = ['sections', 'units', 'occupancies'];

    /**
     * @return void
     */
    public function up(): void
    {
        $this->payerFunctions(
            "pg_catalog.timezone('UTC', pg_catalog.clock_timestamp())",
            "pg_catalog.timezone('UTC', pg_catalog.now())",
        );

        foreach (self::TABLES as $table) {
            $this->execute(sprintf('REVOKE ALL ON %s FROM %s', $table, Rls::ROLE_DEFINER));
        }
        $this->execute(Rls::grantDefiner('units', 'SELECT (id, development_id, payer), UPDATE (payer, modified)'));
    }

    /**
     * @return void
     */
    public function down(): void
    {
        // Column privileges go with the table-level REVOKE, so the grants below are all the definer role holds.
        $this->execute(sprintf('REVOKE ALL ON units FROM %s', Rls::ROLE_DEFINER));
        foreach (self::TABLES as $table) {
            $this->execute(Rls::grantDefiner($table));
        }

        $this->payerFunctions('pg_catalog.clock_timestamp()', 'pg_catalog.now()');
    }

    /**
     * The two functions of 20261125000001, with the clock expressions as the only variable part.
     *
     * @param string $clock Time of a history row.
     * @param string $now Time of the change of the unit.
     * @return void
     */
    private function payerFunctions(string $clock, string $now): void
    {
        $roles = "('owner', 'tenant')";

        foreach (
            Rls::definerFunction('unit_payer_changes_log', [], 'trigger', 'plpgsql', 'VOLATILE', <<<SQL
                BEGIN
                    INSERT INTO public.unit_payer_changes
                        (development_id, unit_id, payer, changed_at, changed_by_user_id)
                    VALUES (
                        NEW.development_id, NEW.id, NEW.payer, {$clock},
                        public.session_user_id()
                    );
                    RETURN NULL;
                END;
            SQL, false) as $sql
        ) {
            $this->execute($sql);
        }

        foreach (
            Rls::definerFunction(
                'unit_set_payer',
                ['p_unit_id' => 'bigint', 'p_payer' => 'text'],
                'void',
                'plpgsql',
                'VOLATILE',
                <<<SQL
                    DECLARE
                        v_development_id bigint;
                        v_allowed boolean;
                    BEGIN
                        SELECT u.development_id INTO v_development_id FROM public.units u WHERE u.id = p_unit_id;
                        v_allowed := public.is_super()
                            OR COALESCE(
                                v_development_id = ANY (public.permission_dev_ids('occupancies.manage')), false
                            );
                        IF v_development_id IS NULL OR NOT v_allowed THEN
                            RAISE EXCEPTION 'Not allowed to change the payer of this unit'
                                USING ERRCODE = 'insufficient_privilege';
                        END IF;
                        IF p_payer IS NULL OR p_payer NOT IN {$roles} THEN
                            RAISE EXCEPTION 'The payer must be owner or tenant'
                                USING ERRCODE = 'invalid_parameter_value';
                        END IF;
                        UPDATE public.units
                        SET payer = p_payer, modified = {$now}
                        WHERE id = p_unit_id AND payer IS DISTINCT FROM p_payer;
                    END;
                SQL,
            ) as $sql
        ) {
            $this->execute($sql);
        }
    }
}
