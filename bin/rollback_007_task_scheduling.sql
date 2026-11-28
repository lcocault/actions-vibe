-- Sauvegarder la base puis déplanifier explicitement toutes les tâches avant ce retour arrière.
BEGIN;
DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM task WHERE status = 'scheduled') THEN
        RAISE EXCEPTION 'Déplanifiez toutes les tâches avant le retour arrière';
    END IF;
END $$;
DROP INDEX task_schedule_idx;
ALTER TABLE task DROP CONSTRAINT task_schedule_check, DROP CONSTRAINT task_status_check,
    DROP CONSTRAINT task_completed_at_check;
ALTER TABLE task ALTER COLUMN status DROP DEFAULT;
UPDATE task SET status = CASE status
    WHEN 'todo' THEN 'a_faire'
    WHEN 'in_progress' THEN 'en_cours'
    WHEN 'done' THEN 'terminee'
    ELSE status END;
ALTER TABLE task ALTER COLUMN status TYPE VARCHAR(10);
ALTER TABLE task
    ALTER COLUMN status SET DEFAULT 'a_faire',
    DROP COLUMN scheduled_start,
    DROP COLUMN scheduled_end,
    ADD CONSTRAINT task_status_check CHECK (status IN ('a_faire', 'en_cours', 'terminee')),
    ADD CONSTRAINT task_completed_at_check CHECK ((status = 'terminee') = (completed_at IS NOT NULL));
COMMIT;
