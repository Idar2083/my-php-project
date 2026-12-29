CREATE TABLE public.catalog_search_state (
    product_id bigint PRIMARY KEY,
    revision bigint NOT NULL DEFAULT 1 CHECK (revision > 0),
    tombstone boolean NOT NULL,
    processed boolean NOT NULL DEFAULT false,
    attempts integer NOT NULL DEFAULT 0 CHECK (attempts >= 0),
    available_at timestamptz NOT NULL DEFAULT pg_catalog.statement_timestamp()
);
CREATE INDEX catalog_search_state_pending ON public.catalog_search_state (available_at, product_id) WHERE NOT processed;
GRANT SELECT ON public.catalog_search_state TO pizza_catalog_worker;
GRANT UPDATE (processed, attempts, available_at) ON public.catalog_search_state TO pizza_catalog_worker;
GRANT SELECT (product_id, revision), INSERT (product_id, tombstone),
    UPDATE (revision, tombstone, processed, attempts, available_at) ON public.catalog_search_state TO pizza_trigger_writer;
CREATE TRIGGER catalog_product_changed AFTER INSERT OR UPDATE OR DELETE ON public.products
    FOR EACH ROW EXECUTE FUNCTION public.catalog_product_changed();
