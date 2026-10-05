Belbur Aqua — Laravel admin design update

This ZIP contains eight changed/new files, plus this guide. It does not contain
.env, dependencies, database data, migrations, or routes. It adapts the Sites
prototype to your real water-utility application. Do not replace your entire
project folder with this ZIP.

APPLY ON A SEPARATE BRANCH
1. In Terminal, cd into your existing belbur-aqua project.
2. Run git status. If you have current work, commit it first using:
   git add .
   git commit -m "Save work before admin design update"
   Review staged files before committing; never commit .env or credentials.
3. Create a branch:
   git switch -c admin-dashboard-design
4. Assuming this ZIP is in Downloads, extract its files into this project:
   unzip -o ~/Downloads/belbur-aqua-design-update.zip -d .
5. Clear compiled Blade views:
   php artisan view:clear
6. Keep your normal Laravel and Vite development servers running. Log in as ADMIN
   and open /dashboard. The new stylesheet is a public asset and does not need a
   dependency install or build. Do not run migrate:fresh or seed for this update.
7. Check customers: search, add/edit, select, connections, meter replacement.
   Check payments, accounts, readings, tariffs, fees, disconnections/reconnections.
   Check settings and log out. Log in as a meter agent to check their original UI.
8. Run php artisan view:cache to verify all views compile, then php artisan view:clear.
   Run your existing test suite against your normal isolated test database.

CONTINUE YOUR ORIGINAL WORK
Before switching branches, commit any changes you intend to keep.
Use git switch - to return to the previous branch. Git switches code files, not
untracked files or database state. This patch never modifies database structure.
The new public stylesheet is untracked until you git add it. Commit the applied
patch before switching branches if you want to preserve the updated branch.

WHAT CHANGED
- Same Sites colour palette, typography, sidebar width, cards and table styling.
- Sidebar links point to your existing operations rather than prototype bookings.
- Overview displays real customer/connection totals, monthly KES payments,
  seven-day meter-reading activity, and the most recent connections.
- Customer directory uses a table while retaining every existing PHP action,
  form, selected-customer panel, and nested connection workflow.
- Other admin operational screens retain their structure and receive the theme.
- Original non-admin navigation and placeholder dashboard are preserved in
  legacy partials. Login and registration views are untouched.
- Admin workspace uses the light design; non-admin appearance remains unchanged.
- No browser sample data, localStorage, fake bookings or AUD values are imported.

VERIFICATION
Checked that customer PHP actions and routes are byte-for-byte unchanged, all
new Blade control directives are paired, and original non-admin templates are
preserved. PHP, Composer dependencies and a browser runtime were unavailable,
so Laravel compilation, runtime tests and visual comparison are still required.
This is an adaptation of the exact design language, not a claim of pixel-perfect
parity on every pre-existing operational form.

FILES
resources/views/dashboard.blade.php
resources/views/partials/aqua-admin-shell.blade.php
resources/views/partials/legacy-app-sidebar.blade.php
resources/views/partials/legacy-dashboard.blade.php
resources/views/partials/aqua-admin-overview.blade.php
resources/views/layouts/app/sidebar.blade.php
resources/views/components/admin/customers/⚡manage-customers.blade.php
public/css/aqua-admin.css
