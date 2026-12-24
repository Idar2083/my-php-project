-- Shared by the administrator preparing existing data and the last fresh migration.
DO $access$
DECLARE
    policy constant jsonb := '{
      "users": "SELECT,INSERT,UPDATE",
      "sessions": "SELECT,INSERT,UPDATE,DELETE",
      "password_reset_tokens": "",
      "personal_access_tokens": "",
      "products": "SELECT,INSERT,UPDATE,DELETE",
      "carts": "SELECT,INSERT,UPDATE",
      "cart_items": "SELECT,INSERT,UPDATE,DELETE",
      "orders": "SELECT,INSERT,UPDATE",
      "order_items": "SELECT,INSERT",
      "payments": "SELECT,INSERT,UPDATE",
      "reports": "SELECT,INSERT,UPDATE",
      "email_deliveries": "INSERT",
      "outbox_events": "SELECT,INSERT,UPDATE",
      "cache": "SELECT,INSERT,UPDATE,DELETE",
      "cache_locks": "SELECT,INSERT,UPDATE,DELETE",
      "jobs": "SELECT,INSERT,UPDATE,DELETE",
      "job_batches": "SELECT,INSERT,UPDATE,DELETE",
      "failed_jobs": "SELECT,INSERT,DELETE",
      "migrations": "SELECT"
    }';
    mode text := coalesce(current_setting('pizza.provision_mode', true), 'install');
    transfer_legacy boolean := mode = 'prepare' AND coalesce(current_setting('pizza.transfer_legacy', true), 'false')::boolean;
    obj record;
    owning_table text;
    rights text;
    worker_rights text;
    owner_id oid := 'pizza_schema_owner'::regrole;
    actual text[];
    expected text[];
BEGIN
    IF (mode <> 'prepare' OR EXISTS (SELECT FROM pg_class WHERE relnamespace = 'public'::regnamespace)) AND EXISTS (
        SELECT FROM jsonb_object_keys(policy) AS t(name)
        WHERE to_regclass(format('public.%I', name)) IS NULL
    ) THEN
        RAISE EXCEPTION 'pizza: incomplete application schema';
    END IF;

    -- Process tables before their owned sequences. ALTER TABLE transfers its
    -- indexes and owned sequences together. Never claim unrelated sequences.
    FOR obj IN
        SELECT oid, relname, relkind FROM pg_class WHERE relnamespace = 'public'::regnamespace
        AND relkind <> 'i' ORDER BY (relkind = 'S'), relname
    LOOP
        worker_rights := '';
        IF obj.relkind = 'r' AND obj.relname IN ('catalog_search_state','catalog_search_control') THEN
            rights := '';
            worker_rights := 'SELECT';
        ELSIF obj.relkind = 'r' AND policy ? obj.relname THEN
            IF obj.relname NOT IN ('sessions','password_reset_tokens','cache','cache_locks','job_batches') AND
                pg_get_serial_sequence(format('public.%I', obj.relname), 'id') IS DISTINCT FROM
                    format('public.%I', obj.relname || '_id_seq')
            THEN RAISE EXCEPTION 'pizza: missing or incompatible id sequence on %', obj.relname; END IF;
            rights := policy ->> obj.relname;
            IF obj.relname = 'products' THEN worker_rights := 'SELECT'; END IF;
            IF transfer_legacy AND (SELECT relowner = session_user::regrole FROM pg_class WHERE oid = obj.oid) THEN
                EXECUTE format('ALTER TABLE public.%I OWNER TO pizza_schema_owner', obj.relname);
            END IF;
        ELSIF (obj.relkind = 'r' AND obj.relname IN ('telescope_entries','telescope_entries_tags','telescope_monitoring'))
            OR (obj.relkind = 'S' AND obj.relname = 'telescope_entries_sequence_seq'
                AND pg_get_serial_sequence('public.telescope_entries', 'sequence') = 'public.telescope_entries_sequence_seq') THEN
            -- Optional profiler storage stays in administrative ownership, without application grants.
            IF NOT EXISTS (SELECT FROM pg_class c JOIN pg_roles r ON r.oid = c.relowner
                WHERE c.oid = obj.oid AND r.rolsuper
                AND NOT EXISTS (SELECT FROM aclexplode(c.relacl) a WHERE a.grantee <> c.relowner))
                OR EXISTS (SELECT FROM pg_attribute WHERE attrelid = obj.oid AND attacl IS NOT NULL)
            THEN RAISE EXCEPTION 'pizza: unexpected profiler ownership or privileges on %', obj.relname; END IF;
            CONTINUE;
        ELSIF obj.relkind = 'S' THEN
            SELECT t.relname INTO owning_table FROM pg_depend d JOIN pg_class t ON t.oid = d.refobjid
                JOIN pg_attribute a ON a.attrelid = t.oid AND a.attnum = d.refobjsubid
                WHERE d.classid = 'pg_class'::regclass AND d.refclassid = 'pg_class'::regclass
                AND d.objid = obj.oid AND d.deptype IN ('a','i') AND a.attname = 'id'
                AND t.relnamespace = 'public'::regnamespace AND policy ? t.relname;
            IF owning_table IS NULL OR obj.relname <> owning_table || '_id_seq' THEN
                RAISE EXCEPTION 'pizza: unknown sequence %', obj.relname;
            END IF;
            rights := CASE WHEN (policy ->> owning_table) LIKE '%INSERT%' THEN 'USAGE' ELSE '' END;
        ELSE
            RAISE EXCEPTION 'pizza: unexpected public relation %', obj.relname;
        END IF;

        IF (SELECT relowner <> owner_id FROM pg_class WHERE oid = obj.oid) THEN
            RAISE EXCEPTION 'pizza: unexpected owner of %', obj.relname;
        END IF;
        IF mode = 'install' OR transfer_legacy THEN
            IF rights <> '' THEN
                EXECUTE format('GRANT %s ON %s public.%I TO pizza_runtime', rights,
                    CASE WHEN obj.relkind = 'S' THEN 'SEQUENCE' ELSE 'TABLE' END, obj.relname);
            END IF;
            IF worker_rights <> '' THEN
                EXECUTE format('GRANT SELECT ON TABLE public.%I TO pizza_catalog_worker', obj.relname);
            END IF;
        END IF;

        -- Exact non-owner ACL also excludes PUBLIC, grant options and auxiliary roles.
        SELECT array_agg(entry ORDER BY entry) INTO expected FROM (
            SELECT 'pizza_runtime:' || unnest(string_to_array(rights, ',')) AS entry
            UNION ALL SELECT 'pizza_catalog_worker:' || unnest(string_to_array(worker_rights, ','))
        ) p;
        SELECT array_agg(entry ORDER BY entry) INTO actual FROM (
            SELECT a.grantee::regrole::text || ':' || a.privilege_type ||
                   CASE WHEN a.is_grantable THEN ':grant' ELSE '' END AS entry
            FROM pg_class c, aclexplode(c.relacl) a WHERE c.oid = obj.oid AND a.grantee <> owner_id
        ) p;
        IF actual IS DISTINCT FROM expected OR (obj.relname <> 'catalog_search_state' AND EXISTS (
            SELECT FROM pg_attribute WHERE attrelid = obj.oid AND attacl IS NOT NULL
        )) THEN
            RAISE EXCEPTION 'pizza: unexpected privileges on %', obj.relname;
        END IF;
        IF obj.relname = 'catalog_search_state' THEN
            SELECT array_agg(entry ORDER BY entry) INTO actual FROM (
                SELECT attname || ':' || a.grantee::regrole::text || ':' || a.privilege_type ||
                    CASE WHEN a.is_grantable THEN ':grant' ELSE '' END AS entry
                FROM pg_attribute c, aclexplode(c.attacl) a WHERE c.attrelid = obj.oid
            ) p;
            SELECT array_agg(entry ORDER BY entry) INTO expected FROM (
                SELECT unnest(ARRAY['processed','attempts','available_at']) || ':pizza_catalog_worker:UPDATE' AS entry
                UNION ALL SELECT unnest(ARRAY['product_id','revision']) || ':pizza_trigger_writer:SELECT'
                UNION ALL SELECT unnest(ARRAY['product_id','tombstone']) || ':pizza_trigger_writer:INSERT'
                UNION ALL SELECT unnest(ARRAY['revision','tombstone','processed','attempts','available_at']) || ':pizza_trigger_writer:UPDATE'
            ) p;
            IF actual IS DISTINCT FROM expected THEN RAISE EXCEPTION 'pizza: unexpected catalog column grants'; END IF;
        END IF;
    END LOOP;
END
$access$;
