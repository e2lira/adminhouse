# Runbook: occupancies

Applies to `occupancies` and their screens (change `developments-units`, PRs 5a and 5c; spec occupancies "History is kept").

## What staff can and cannot do

Staff (administrator and data_entry, `occupancies.manage`) create occupancies and end them by giving an end date. An existing occupancy never changes in any other way: the application refuses it and a database trigger refuses it for every login. Nobody deletes an occupancy through the application. The period is half-open, `[starts_on, ends_on)`: the day an occupancy ends is already free for the next one, and the day it starts is taken.

Ending is retroactive-safe (an end date in the past is accepted) and is set once: a second end date is refused, also when two people end the same occupancy at the same moment.

## Correcting a wrongly captured occupancy

Wrong role, wrong person, wrong start day or a wrong primary flag cannot be edited. The super-administrator deletes the row and staff capture it again.

1. Get approval from a second person and open a change-log entry that names the occupancy, the unit, the development and the reason.
2. Back up the row (`COPY (SELECT * FROM occupancies WHERE id = :id) TO ...`) and keep the file with the change record.
3. As the super-administrator, in the application database session with a request context (not the owner login), `DELETE FROM occupancies WHERE id = :id`. Only the super-administrator holds DELETE on this table. The unit and the person are untouched.
4. Staff capture the occupancy again from the unit page. If the wrong row was the primary one, delete it first: the second primary of the same role would be refused.

A mistaken end date is corrected the same way (delete and capture again with the right end date): the end is set once.

## What creating or ending an occupancy never does

It never creates a user, sends an invitation, or creates or ends a Resident role assignment (D7). Giving a person a login, and limiting a resident to their own units, belong to the deferred resident lifecycle change.

## People of other developments

An occupancy needs a person linked to the unit's development. A person that does not exist and a person linked only to another development get the same answer on purpose (no way to probe which ids exist). Linking an existing person to a development is not available (AD10): shared people come from the migration stage.
