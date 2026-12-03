<?php

/*
|--------------------------------------------------------------------------
| Employee roles and permissions
|--------------------------------------------------------------------------
| Enforced on the server (EnsurePermission middleware, EnforceRecordOwnership
| middleware and OwnerFilter). The desktop app only uses them to hide
| actions; hiding is never the security boundary.
|
| records.view_all     choose "All employees" / another employee in filters (read only)
| records.modify_any   edit records created by / assigned to someone else
| records.reassign     change who a record is assigned to (other than yourself)
| records.delete       delete any record
| records.delete_own   delete records you created or are assigned to
| catalog.manage       products, packs, configurator, releases, news
| billing.manage       maintenance, invoices, receipts, renewal quotes
| settings.manage      pipeline, form options, workflow configuration, scheduling
| employees.manage     employee accounts, roles, sessions/tokens
| audit.view           read the audit log
|
| An employee's can_view_all_records column (when not null) overrides
| records.view_all for that person only.
*/

return [
    'roles' => [
        'admin' => ['*'],
        'manager' => [
            'records.view_all',
            'records.modify_any',
            'records.reassign',
            'records.delete',
            'records.delete_own',
            'catalog.manage',
            'billing.manage',
        ],
        'employee' => [
            'records.view_all',
            'records.delete_own',
        ],
    ],
];
