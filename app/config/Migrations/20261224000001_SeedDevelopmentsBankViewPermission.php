<?php
declare(strict_types=1);

use Migrations\BaseMigration;

/**
 * Seeds `developments_bank.view`: who may see the bank name and account of a development (AD6, design A8).
 *
 * `administrator` and `accountant` hold it; `super_administrator` needs no rows (RB-R4). The code ends in `.view`
 * because that suffix is what makes a permission a read one (`AccessControl`, `permission_dev_ids`): a read-only
 * assignment keeps it, and an archived development stays readable.
 *
 * The rule is enforced by the application only: row-level security is per row, so the columns stay readable to any
 * session that may read the development. `down()` removes the permission and every grant of it, including grants added
 * by hand.
 */
class SeedDevelopmentsBankViewPermission extends BaseMigration
{
    private const PERMISSION = 'developments_bank.view';

    private const ROLES = ['administrator', 'accountant'];

    /**
     * @return void
     */
    public function up(): void
    {
        $this->execute(sprintf(
            "INSERT INTO permissions (code, description) VALUES ('%s', '%s')",
            self::PERMISSION,
            'See the bank name and account of a development',
        ));

        foreach (self::ROLES as $role) {
            $this->execute(sprintf(
                "INSERT INTO role_permissions (role_id, permission_id)
                 SELECT r.id, p.id FROM roles r, permissions p WHERE r.code = '%s' AND p.code = '%s'",
                $role,
                self::PERMISSION,
            ));
        }
    }

    /**
     * @return void
     */
    public function down(): void
    {
        $this->execute(sprintf(
            "DELETE FROM role_permissions WHERE permission_id IN (SELECT id FROM permissions WHERE code = '%s')",
            self::PERMISSION,
        ));
        $this->execute(sprintf("DELETE FROM permissions WHERE code = '%s'", self::PERMISSION));
    }
}
