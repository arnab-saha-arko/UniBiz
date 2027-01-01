# UniBiz - Supply Chain & Logistics Portal (CSE370)

## Setup (XAMPP)
1. Put the `prototype2` folder in `htdocs` (replace the old one) and start Apache and MySQL.
2. Either start fresh: import `init_database.sql`, then `transactions_setup.sql` (the first one ERASES the database).
   Or keep your data from the previous version: run only `upgrade.sql`.
3. Open http://localhost/prototype2/

## Demo accounts (fresh import; password 1234)
| Account | BIN | Branch ID | Employee ID |
|---|---|---|---|
| Main (CEO), Apex Retail | BIN-100001 | - | - |
| Regional Manager | BIN-100001 | 1 | EMP-102 |
| Regional Staff | BIN-100001 | 1 | EMP-103 |
| Main (CEO), Bengal Apparel | BIN-100003 | - | - |
| Regional Staff, Bengal Apparel | BIN-100003 | 4 | EMP-902 |

Staff join code for the demo businesses (used in Regional sign up): `join123`

## Who gets notified
| Who posts | Who is notified |
|---|---|
| CEO | Managers and Staff of the chosen branch(es) |
| Manager | Staff of that branch, and the CEO |
| Staff | That branch's Manager |
| System (low stock, payment received) | That branch's Manager |
