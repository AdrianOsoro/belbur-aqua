Belbur Aqua compact overview update

Contains two files only:
resources/views/partials/aqua-admin-overview.blade.php
public/css/aqua-overview.css

The overview automatically loads the separate stylesheet. Keep your current
shell and aqua-admin.css, including the button fix. No dependency installation,
asset build, migrations, database changes or route edits are needed.

Apply:
1. Save/commit your current work and optionally create a new Git branch.
2. From your belbur-aqua project folder, run:
   unzip -o ~/Downloads/belbur-aqua-compact-overview.zip -d .
   php artisan view:clear
3. Hard-refresh Chrome with Command + Shift + R.
4. Verify Overview, meter readings, customer links and both service shortcuts.
5. Run php artisan view:cache to check Blade compilation on your Mac, followed
   by php artisan view:clear.

Changes: shorter metric cards, tighter dashboard spacing, a numbered daily
meter-reading axis, zero values drawn at zero height, visible daily values,
compact service shortcuts, responsive sizing, and the existing recent-connections
table. Existing database calculations are unchanged except chart scaling.
Month selection and billing/water-balance charts are not included in this pass.

Checks completed: paired Blade directives, CSS braces, chart scale cases for
zero/low/high counts, no broad Flux button or white-card overrides. PHP/Laravel
runtime and visual browser verification were unavailable here; verify locally.

Rollback: restore the overview partial from your saved Git commit. The separate
CSS file is then unused; it does not need to be deleted to restore the design.
