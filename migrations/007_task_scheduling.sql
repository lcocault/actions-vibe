-- Le changement de vocabulaire et les contraintes sont appliqués ensemble.
BEGIN;
ALTER TABLE task DROP CONSTRAINT task_status_check, DROP CONSTRAINT task_completed_at_check;
ALTER TABLE task ALTER COLUMN status TYPE VARCHAR(20);
ALTER TABLE task ALTER COLUMN status DROP DEFAULT;
UPDATE task SET status = CASE status
    WHEN 'a_faire' THEN 'todo'
    WHEN 'en_cours' THEN 'in_progress'
    WHEN 'terminee' THEN 'done'
    ELSE status END;
ALTER TABLE task
    ALTER COLUMN status SET DEFAULT 'todo',
    ADD COLUMN scheduled_start TIMESTAMPTZ,
    ADD COLUMN scheduled_end TIMESTAMPTZ,
    ADD CONSTRAINT task_status_check CHECK (status IN ('todo', 'scheduled', 'in_progress', 'done')),
    ADD CONSTRAINT task_completed_at_check CHECK ((status = 'done') = (completed_at IS NOT NULL)),
    ADD CONSTRAINT task_schedule_check CHECK (
        (status = 'scheduled' AND scheduled_start IS NOT NULL AND scheduled_end IS NOT NULL
            AND scheduled_end > scheduled_start
            AND date_trunc('second', scheduled_start AT TIME ZONE 'UTC') = scheduled_start AT TIME ZONE 'UTC'
            AND date_trunc('second', scheduled_end AT TIME ZONE 'UTC') = scheduled_end AT TIME ZONE 'UTC')
        OR (status <> 'scheduled' AND scheduled_start IS NULL AND scheduled_end IS NULL)
    );
CREATE INDEX task_schedule_idx ON task (scheduled_start, scheduled_end) WHERE status = 'scheduled';
COMMIT;
