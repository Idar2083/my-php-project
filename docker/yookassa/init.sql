\getenv app_password CHECKOUT_PASSWORD
\getenv db_marker CHECKOUT_MARKER
CREATE ROLE checkout_app LOGIN PASSWORD :'app_password';
REVOKE ALL ON DATABASE pizza_yookassa FROM PUBLIC;
GRANT CONNECT ON DATABASE pizza_yookassa TO checkout_app;
GRANT USAGE, CREATE ON SCHEMA public TO checkout_app;
SELECT format('COMMENT ON DATABASE pizza_yookassa IS %L', 'pizza-yookassa-test:' || (:'db_marker'::uuid)::text) \gexec
