-- QA Impact index, schema version 1.
--
-- Facts extracted from one file are stored once per (content, path, extractor version) in
-- fact_set and never modified. A snapshot is one revision's view: the list of indexed paths,
-- each pointing at its fact set. Stale facts cannot leak into a snapshot because a snapshot
-- only references the fact sets of the content it contains.

CREATE TABLE meta (
    key   TEXT PRIMARY KEY,
    value TEXT NOT NULL
);

CREATE TABLE fact_set (
    id          INTEGER PRIMARY KEY,
    fact_key    TEXT    NOT NULL UNIQUE,   -- sha1(content_sha \0 path \0 extractor)
    content_sha TEXT    NOT NULL,          -- Git blob SHA (computed the same way for untracked vendor files)
    path        TEXT    NOT NULL,          -- path the facts were extracted for
    extractor   TEXT    NOT NULL,          -- e.g. "php@1"
    status      TEXT    NOT NULL CHECK (status IN ('ok', 'parse_error', 'skipped')),   -- skipped: larger than index.max_file_kb
    created_at  INTEGER NOT NULL
);

CREATE TABLE symbol (
    fact_set_id    INTEGER NOT NULL REFERENCES fact_set (id) ON DELETE CASCADE,
    symbol_key     TEXT    NOT NULL,
    display        TEXT    NOT NULL,
    kind           TEXT    NOT NULL,
    parent_key     TEXT,
    start_line     INTEGER NOT NULL,
    end_line       INTEGER NOT NULL,
    signature_hash TEXT    NOT NULL,
    token_hash     TEXT    NOT NULL
);
CREATE INDEX symbol_by_key ON symbol (symbol_key);
CREATE INDEX symbol_by_fact_set ON symbol (fact_set_id);

-- Relationships. Stage 5 adds di_preference, plugin, observer, route, cron, consumer, virtual_type.
CREATE TABLE edge (
    fact_set_id INTEGER NOT NULL REFERENCES fact_set (id) ON DELETE CASCADE,
    src_key     TEXT    NOT NULL,
    src_display TEXT    NOT NULL,
    dst_key     TEXT    NOT NULL,
    dst_display TEXT    NOT NULL,
    kind        TEXT    NOT NULL,
    strength    TEXT    NOT NULL CHECK (strength IN ('proven', 'inferred')),
    via         TEXT,
    area        TEXT    NOT NULL DEFAULT 'global',
    line        INTEGER NOT NULL
);
CREATE INDEX edge_by_dst ON edge (dst_key);
CREATE INDEX edge_by_src ON edge (src_key);
CREATE INDEX edge_by_fact_set ON edge (fact_set_id);

CREATE TABLE unresolved (
    fact_set_id INTEGER NOT NULL REFERENCES fact_set (id) ON DELETE CASCADE,
    src_key     TEXT    NOT NULL,
    src_display TEXT    NOT NULL,
    reason      TEXT    NOT NULL,
    expression  TEXT    NOT NULL,
    member      TEXT,
    candidates  TEXT    NOT NULL DEFAULT '[]',   -- JSON list of class names
    line        INTEGER NOT NULL
);
CREATE INDEX unresolved_by_src ON unresolved (src_key);
CREATE INDEX unresolved_by_fact_set ON unresolved (fact_set_id);

CREATE TABLE parse_error (
    fact_set_id INTEGER NOT NULL REFERENCES fact_set (id) ON DELETE CASCADE,
    line        INTEGER NOT NULL,
    message     TEXT    NOT NULL
);
CREATE INDEX parse_error_by_fact_set ON parse_error (fact_set_id);

-- Technical entry points (REST routes, controllers, cron jobs, consumers). Filled from Stage 5.
CREATE TABLE entry_point (
    fact_set_id INTEGER NOT NULL REFERENCES fact_set (id) ON DELETE CASCADE,
    ep_id       TEXT    NOT NULL,
    kind        TEXT    NOT NULL,
    area        TEXT    NOT NULL DEFAULT 'global',
    target_key  TEXT    NOT NULL,
    line        INTEGER NOT NULL
);
CREATE INDEX entry_point_by_target ON entry_point (target_key);
CREATE INDEX entry_point_by_fact_set ON entry_point (fact_set_id);

CREATE TABLE snapshot (
    id           INTEGER PRIMARY KEY,
    commit_sha   TEXT    NOT NULL,
    input_hash   TEXT    NOT NULL,   -- schema, extractor versions and index settings
    content_hash TEXT    NOT NULL,   -- sha1 of the sorted (path, content_sha, source) list
    status       TEXT    NOT NULL CHECK (status IN ('building', 'complete')),
    vendor_state TEXT    NOT NULL CHECK (vendor_state IN ('none', 'tracked', 'indexed', 'unavailable', 'disabled')),
    file_count   INTEGER NOT NULL DEFAULT 0,
    created_at   INTEGER NOT NULL,
    last_used_at INTEGER NOT NULL
);
CREATE UNIQUE INDEX snapshot_complete ON snapshot (commit_sha, input_hash, content_hash) WHERE status = 'complete';

CREATE TABLE snapshot_file (
    snapshot_id INTEGER NOT NULL REFERENCES snapshot (id) ON DELETE CASCADE,
    path        TEXT    NOT NULL,
    content_sha TEXT    NOT NULL,
    source      TEXT    NOT NULL CHECK (source IN ('git', 'vendor')),
    fact_set_id INTEGER REFERENCES fact_set (id),   -- NULL when no extractor handles the file yet
    PRIMARY KEY (snapshot_id, path)
) WITHOUT ROWID;
CREATE INDEX snapshot_file_by_fact_set ON snapshot_file (fact_set_id, snapshot_id);

-- Facts that depend on several files at once (merged Magento configuration). Filled from Stage 5.
CREATE TABLE snapshot_derived (
    snapshot_id INTEGER NOT NULL REFERENCES snapshot (id) ON DELETE CASCADE,
    adapter     TEXT    NOT NULL,
    input_hash  TEXT    NOT NULL,
    fact_set_id INTEGER NOT NULL REFERENCES fact_set (id),
    PRIMARY KEY (snapshot_id, adapter)
) WITHOUT ROWID;

-- Avoids re-reading unchanged untracked vendor files: (size, mtime, inode) → content SHA.
CREATE TABLE file_stat_cache (
    path        TEXT    PRIMARY KEY,
    size        INTEGER NOT NULL,
    mtime       INTEGER NOT NULL,
    inode       INTEGER NOT NULL,
    content_sha TEXT    NOT NULL
) WITHOUT ROWID;
