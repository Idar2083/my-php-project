BEGIN
    IF TG_RELID <> 'public.products'::pg_catalog.regclass OR TG_NAME <> 'catalog_product_changed'
        OR TG_WHEN <> 'AFTER' OR TG_LEVEL <> 'ROW' OR TG_NARGS <> 0 THEN
        RAISE EXCEPTION 'Unexpected catalog trigger context';
    END IF;

    IF TG_OP = 'DELETE' OR (TG_OP = 'UPDATE' AND OLD.id IS DISTINCT FROM NEW.id) THEN
        INSERT INTO public.catalog_search_state AS s (product_id, tombstone)
        VALUES (OLD.id, true)
        ON CONFLICT (product_id) DO UPDATE SET revision = s.revision + 1,
            tombstone = true, processed = false, attempts = 0, available_at = pg_catalog.statement_timestamp();
    END IF;
    IF TG_OP <> 'DELETE' THEN
        INSERT INTO public.catalog_search_state AS s (product_id, tombstone)
        VALUES (NEW.id, false)
        ON CONFLICT (product_id) DO UPDATE SET revision = s.revision + 1,
            tombstone = false, processed = false, attempts = 0, available_at = pg_catalog.statement_timestamp();
    END IF;
    RETURN NULL;
END
