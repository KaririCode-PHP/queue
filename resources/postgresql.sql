-- Install once in a trusted schema on the queue connection's search_path.
BEGIN;
CREATE TABLE kc_queue_jobs (
    queue_name text NOT NULL,
    job_id text NOT NULL,
    position bigint GENERATED ALWAYS AS IDENTITY,
    batch_id text,
    payload text NOT NULL,
    priority integer NOT NULL,
    state text NOT NULL DEFAULT 'waiting' CHECK (state IN ('waiting','reserved','failed','poison')),
    available_at timestamptz NOT NULL,
    receipt text,
    deliveries integer NOT NULL DEFAULT 0 CHECK (deliveries >= 0),
    PRIMARY KEY (queue_name, job_id),
    CHECK ((state = 'reserved') = (receipt IS NOT NULL))
);
CREATE INDEX kc_queue_ready ON kc_queue_jobs (queue_name, priority DESC, position)
    WHERE state IN ('waiting','reserved');
CREATE INDEX kc_queue_due ON kc_queue_jobs (queue_name, available_at)
    WHERE state IN ('waiting','reserved');
CREATE INDEX kc_queue_failed ON kc_queue_jobs (queue_name, position DESC)
    WHERE state = 'failed';
CREATE TABLE kc_queue_batches (
    queue_name text NOT NULL,
    batch_id text NOT NULL,
    total bigint NOT NULL CHECK (total > 0),
    completed bigint NOT NULL DEFAULT 0 CHECK (completed >= 0),
    failed bigint NOT NULL DEFAULT 0 CHECK (failed >= 0),
    cancelled bigint NOT NULL DEFAULT 0 CHECK (cancelled >= 0),
    PRIMARY KEY (queue_name, batch_id),
    CHECK (completed + failed + cancelled <= total)
);
COMMIT;
