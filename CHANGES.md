# Changes in this version
- Home page: three options (Sign up, Log in, Public view).
- One log in page: BIN, then Main (password) or Regional (Branch ID, Employee ID, password).
- Sign up: two tabs. Main (business + CEO) and Regional (Manager, Staff).
- NID is asked only at sign up.
- CEO dashboard and business dashboard merged: "CEO instruct" and "Status" tabs.
- Branch dashboard for every branch. The CEO can open any of their branches and use the Manager pages.
- Activity log: anyone can post an update; unread badge, notice and pop-up for the right people.
- New look: one shared layout (includes/layout.php) and stylesheet.

## Database
- One new column: employee.last_seen_log_id (remembers what each person has read).
- business.business_password now holds the staff join code; the CEO logs in with their own password.
- employee.nid_verified is no longer used (left in place).

## Files replaced
business_login.php, employee_login.php -> login.php
business_signup.php, employee_signup.php -> signup.php
business_dashboard.php -> Status tab of ceo_dashboard.php
