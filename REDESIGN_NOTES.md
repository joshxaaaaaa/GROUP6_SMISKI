# SMISKI UI/UX redesign: notes

New files
- assets/css/smiski.css  (storefront: tokens, components, Glow Mode theme)
- assets/css/admin.css   (admin shell, tables, modals, reports)

Unchanged by design
- config/db.php, database.sql, every SQL query, form name="" attributes, POST/GET routes,
  CSRF/session checks, upload paths, redirects. The PHP logic block at the top of each page
  is byte-identical to the original.
- Original page JavaScript (checkout totals, order selection, register validation, admin modals,
  Chart.js data) is kept verbatim. Only chart colours were changed.

Additive, presentation-only
- Lights Off / Glow Mode toggle (localStorage key: smiski-theme)
- Mobile drawer, header search (uses existing index.php?search=)
- Product page quantity stepper: repeats the existing cart.php?action=add&ajax=1 request
- Receipt dropzone preview (the file input name/id are untouched)
- Stock labels: Sold out (0), Low stock (1-5), In stock (6+) on the storefront
