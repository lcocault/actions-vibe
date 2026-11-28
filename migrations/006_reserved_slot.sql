-- Réunions importées ; la clé externe est unique au sein de chaque catégorie.

CREATE TABLE reserved_slot (
    id          BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    title       VARCHAR(255) NOT NULL CHECK (btrim(title) <> ''),
    starts_at   TIMESTAMPTZ NOT NULL CHECK (date_trunc('second', starts_at AT TIME ZONE 'UTC') = starts_at AT TIME ZONE 'UTC'),
    ends_at     TIMESTAMPTZ NOT NULL
        CHECK (ends_at >= starts_at + INTERVAL '1 minute')
        CHECK (date_trunc('second', ends_at AT TIME ZONE 'UTC') = ends_at AT TIME ZONE 'UTC'),
    category    VARCHAR(10) NOT NULL CHECK (category IN ('Pro', 'Perso')),
    external_id VARCHAR(255) NOT NULL CHECK (btrim(external_id) <> ''),
    created_at  TIMESTAMPTZ NOT NULL DEFAULT now(),
    updated_at  TIMESTAMPTZ NOT NULL DEFAULT now(),
    CONSTRAINT reserved_slot_category_external_id_key UNIQUE (category, external_id)
);

CREATE INDEX reserved_slot_period_idx ON reserved_slot (starts_at, ends_at);
CREATE INDEX reserved_slot_category_period_idx ON reserved_slot (category, starts_at, ends_at);
