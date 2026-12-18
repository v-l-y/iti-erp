ITI ERP - upload package for Hostinger shared hosting
=====================================================

Full guide: DEPLOYMENT.md, section 8 "Hostinger shared hosting", in the repository.

This package contains ONLY:
  public_html/    built frontend (index.html, assets/) + .htaccess
  api/            backend code, setup scripts (bin/), schema.sql, .env.example,
                  deploy-manifest.txt + deploy-sync.php (makes the server match the package).
                  This folder is OUTSIDE the web roots.
  api/public/     API subdomain document root: index.php + .htaccess

It does NOT contain: .env, tests, the dummy-data loader, node_modules, the PHP dev-server router.
Never upload frontend/tests or run any *.mjs script against the live site or its database.

Where it goes (hPanel -> File Manager, account home /home/<user>/domains/<domain>/):
  1. Main domain (e.g. iti-erp.in): document root public_html.
     Upload the contents of public_html/ into public_html/.
  2. API subdomain (e.g. api.iti-erp.in): upload the whole api/ folder to domains/<domain>/api/
     (a sibling of public_html/, outside it). In hPanel -> Domains -> Subdomains, set its
     document root to domains/<domain>/api/public.
  3. Create api/.env (outside the document root) from backend/.env.production (made on your PC with
     php backend/bin/prepare-production-env.php https://<domain>), filled with the hPanel database
     name, user and password. DB_HOST=127.0.0.1, DB_PORT=3306. Never upload it anywhere else.
  4. Remove old hashed files from public_html/assets/ only after the new site works (optional).
  5. Remove the old public_html/api/ folder after the new API works.

Then, from SSH (hPanel -> Advanced -> SSH Access) in domains/<domain>/api:
  php bin/schema-upgrade-check.php            (existing database) or
  echo "APPLY <db_name>" | php bin/apply-schema.php   (new, empty database only)
  php bin/global-master.php ... / php bin/academic-intake.php ...   (verified DGT values only)
  php bin/invite-principal.php <email> <username>

Checks after upload:
  https://<api-subdomain>/api/health                -> {"status":"ok"}
  https://<api-subdomain>/.env                      -> 403/404 (it is outside the document root)
  https://<domain>/api/                             -> 403
  https://<domain>/                                 -> login page
