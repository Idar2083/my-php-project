-- psql runs all files and password prompts in one transaction.
\if :prepare
\else
    SET TRANSACTION READ ONLY;
\endif
SET LOCAL search_path = pg_catalog;
SET LOCAL lock_timeout = '5s';
SET LOCAL statement_timeout = '60s';
SELECT pg_advisory_xact_lock(150202, 150203);
SELECT set_config('pizza.provision_mode', :'mode', true);
SET LOCAL password_encryption = 'scram-sha-256';

DO $inventory$
BEGIN
    IF current_setting('server_version_num')::int / 10000 <> 15
       OR current_database() IN ('postgres','template0','template1')
       OR NOT (SELECT rolsuper FROM pg_roles WHERE rolname = session_user)
       OR current_user <> session_user
       OR session_user IN ('pizza_db_owner','pizza_schema_owner','pizza_trigger_writer','pizza_migrator','pizza_runtime','pizza_catalog_worker')
    THEN RAISE EXCEPTION 'pizza: expected a dedicated PostgreSQL 15 application database and its administrator'; END IF;

    IF EXISTS (SELECT FROM pg_namespace WHERE nspname !~ '^pg_' AND nspname NOT IN ('information_schema','public'))
       OR EXISTS (SELECT FROM pg_proc WHERE pronamespace = 'public'::regnamespace
           AND oid IS DISTINCT FROM to_regprocedure('public.catalog_product_changed()'))
       OR EXISTS (SELECT FROM pg_type WHERE typnamespace = 'public'::regnamespace
           AND typrelid = 0 AND typelem = 0)
       OR EXISTS (SELECT FROM pg_event_trigger)
       OR EXISTS (SELECT FROM pg_trigger WHERE NOT tgisinternal AND NOT (
           tgrelid IS NOT DISTINCT FROM to_regclass('public.products') AND tgname = 'catalog_product_changed'
           AND tgfoid IS NOT DISTINCT FROM to_regprocedure('public.catalog_product_changed()')
           AND pg_get_triggerdef(oid) = 'CREATE TRIGGER catalog_product_changed AFTER INSERT OR DELETE OR UPDATE ON public.products FOR EACH ROW EXECUTE FUNCTION public.catalog_product_changed()'
           AND tgenabled = 'O' AND tgparentid = 0))
       OR EXISTS (SELECT FROM pg_extension WHERE extname <> 'plpgsql')
       OR EXISTS (SELECT FROM pg_rewrite WHERE ev_class IN (SELECT oid FROM pg_class WHERE relnamespace = 'public'::regnamespace))
       OR EXISTS (SELECT FROM pg_class WHERE relnamespace = 'public'::regnamespace AND (relrowsecurity OR relispartition OR relpersistence <> 'p'))
       OR EXISTS (SELECT FROM pg_database WHERE datname = current_database() AND pg_get_userbyid(datdba) NOT IN (session_user, 'pizza_db_owner'))
       OR NOT EXISTS (SELECT FROM pg_namespace WHERE nspname = 'public' AND pg_get_userbyid(nspowner) IN ('pg_database_owner',session_user,'pizza_schema_owner'))
    THEN RAISE EXCEPTION 'pizza: unexpected database, schema owner, extension, trigger, function or relation'; END IF;
END
$inventory$;

-- Existing roles are cluster-wide. Never adopt another database's roles.
SELECT count(*) = 0 AS fresh_roles FROM pg_roles
WHERE rolname IN ('pizza_db_owner','pizza_schema_owner','pizza_migrator','pizza_runtime','pizza_trigger_writer','pizza_catalog_worker') \gset
\if :fresh_roles
    \if :prepare
        SELECT set_config('pizza.transfer_legacy', 'true', true);
        CREATE ROLE pizza_db_owner NOLOGIN;
        CREATE ROLE pizza_schema_owner NOLOGIN;
        CREATE ROLE pizza_migrator LOGIN NOINHERIT;
        CREATE ROLE pizza_runtime LOGIN;
        CREATE ROLE pizza_trigger_writer NOLOGIN;
        CREATE ROLE pizza_catalog_worker LOGIN;
        GRANT pizza_schema_owner TO pizza_migrator;
        \password pizza_runtime
        \password pizza_migrator
        \password pizza_catalog_worker
    \else
        DO $$ BEGIN RAISE EXCEPTION 'pizza: roles have not been prepared'; END $$;
    \endif
\else
    DO $$ BEGIN
        IF NOT EXISTS (SELECT FROM pg_database WHERE datname = current_database() AND pg_get_userbyid(datdba) = 'pizza_db_owner')
        THEN RAISE EXCEPTION 'pizza: existing cluster roles are not bound to this database'; END IF;
    END $$;
\endif

\if :fresh_roles
    SELECT format('ALTER DATABASE %I OWNER TO pizza_db_owner', current_database()) \gexec
    SELECT format('REVOKE ALL ON DATABASE %I FROM PUBLIC', current_database()) \gexec
    SELECT format('GRANT CONNECT ON DATABASE %I TO pizza_runtime,pizza_catalog_worker,pizza_migrator', current_database()) \gexec
    ALTER SCHEMA public OWNER TO pizza_schema_owner;
    REVOKE ALL ON SCHEMA public FROM PUBLIC;
    GRANT USAGE ON SCHEMA public TO pizza_runtime, pizza_catalog_worker;
    ALTER DEFAULT PRIVILEGES FOR ROLE pizza_schema_owner REVOKE EXECUTE ON FUNCTIONS FROM PUBLIC;
\endif

SELECT to_regprocedure('public.catalog_product_changed()') IS NULL AND :'prepare'::boolean AS install_function \gset
\if :install_function
    CREATE FUNCTION public.catalog_product_changed() RETURNS trigger LANGUAGE plpgsql
        SECURITY DEFINER SET search_path = pg_catalog AS :'catalog_body';
    ALTER FUNCTION public.catalog_product_changed() OWNER TO pizza_trigger_writer;
    REVOKE ALL ON FUNCTION public.catalog_product_changed() FROM PUBLIC;
    GRANT EXECUTE ON FUNCTION public.catalog_product_changed() TO pizza_schema_owner;
    GRANT USAGE ON SCHEMA public TO pizza_trigger_writer;
\endif
SELECT set_config('pizza.catalog_body', :'catalog_body', true);
