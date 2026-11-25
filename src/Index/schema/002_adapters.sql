-- QA Impact index, schema version 2 (Stage 5: framework adapters).
--
-- Version 1 indexes are discarded: the PHP extractor moved to php@2 (event dispatch edges and
-- symbol flags), so every PHP fact set had to be re-extracted anyway, and the fact tables gained
-- columns. The stat cache of untracked vendor files is still valid and is kept.
--
-- New in version 2:
--   * config_fact   raw declarations read from one configuration file (di.xml, webapi.xml, …)
--   * module        components discovered by an adapter (modules, themes, libraries)
--   * issue         what an adapter could not resolve or deliberately ignored
--   * derived fact sets: facts merged from many files (effective DI configuration per area,
--     entry points). A snapshot links them through snapshot_derived; their rows carry their own
--     evidence path because they come from several files.
--   * edge.area '*' means "in every area" (PHP code is area-independent); other values name one area.

DROP TABLE IF EXISTS snapshot_derived;
DROP TABLE IF EXISTS snapshot_file;
DROP TABLE IF EXISTS snapshot;
DROP TABLE IF EXISTS entry_point;
DROP TABLE IF EXISTS parse_error;
DROP TABLE IF EXISTS unresolved;
DROP TABLE IF EXISTS edge;
DROP TABLE IF EXISTS symbol;
DROP TABLE IF EXISTS fact_set;

CREATE TABLE fact_set (
    id          INTEGER PRIMARY KEY,
    fact_key    TEXT    NOT NULL UNIQUE,   -- per file: sha1(content_sha \0 path \0 extractors); derived: sha1(adapter \0 input_hash \0 content_hash)
    content_sha TEXT    NOT NULL,          -- Git blob SHA of the file; for a derived set, the snapshot content hash
    path        TEXT    NOT NULL,          -- file the facts were extracted from; '' for a derived set
    extractor   TEXT    NOT NULL,          -- e.g. "php@2", "php@2+magento-registration@1", "magento-derived@1"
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
    token_hash     TEXT    NOT NULL,
    flags          TEXT    NOT NULL DEFAULT ''   -- space-separated: abstract final static public protected private
);
CREATE INDEX symbol_by_key ON symbol (symbol_key);
CREATE INDEX symbol_by_fact_set ON symbol (fact_set_id);

-- Relationships. Per-file edges take their path from the file; derived edges carry `path`.
-- PHP kinds: call static_call new function_call const_fetch extends implements uses_trait dispatch
-- Magento kinds: di_preference plugin virtual_type observer generated
CREATE TABLE edge (
    fact_set_id INTEGER NOT NULL REFERENCES fact_set (id) ON DELETE CASCADE,
    src_key     TEXT    NOT NULL,
    src_display TEXT    NOT NULL,
    dst_key     TEXT    NOT NULL,
    dst_display TEXT    NOT NULL,
    kind        TEXT    NOT NULL,
    strength    TEXT    NOT NULL CHECK (strength IN ('proven', 'inferred')),
    via         TEXT,
    area        TEXT    NOT NULL DEFAULT '*',
    path        TEXT,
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

-- Raw declarations of one configuration file, before any merging (per-file fact sets).
CREATE TABLE config_fact (
    fact_set_id INTEGER NOT NULL REFERENCES fact_set (id) ON DELETE CASCADE,
    type        TEXT    NOT NULL,   -- preference plugin virtual_type argument webapi_route observer cron_job route consumer graphql_resolver registration module_status module_declaration
    area        TEXT    NOT NULL,   -- area of the file's location (etc/<area>/…); 'global' otherwise
    subject     TEXT    NOT NULL,   -- what is configured: interface, intercepted type, event, "METHOD url", job, module …
    name        TEXT    NOT NULL,   -- declaration name inside the subject ('' when it has none)
    value       TEXT    NOT NULL,   -- class, "Class::method", frontName … ('' when absent)
    data        TEXT    NOT NULL,   -- JSON object with the remaining attributes
    line        INTEGER NOT NULL
);
CREATE INDEX config_fact_by_fact_set ON config_fact (fact_set_id);

-- Technical entry points (REST routes, controllers, cron jobs, consumers, GraphQL fields). Derived.
CREATE TABLE entry_point (
    fact_set_id    INTEGER NOT NULL REFERENCES fact_set (id) ON DELETE CASCADE,
    ep_id          TEXT    NOT NULL,   -- e.g. ep:rest:GET:/V1/acme/greeting
    kind           TEXT    NOT NULL,   -- rest soap http graphql cron consumer
    area           TEXT    NOT NULL,
    target_key     TEXT    NOT NULL,
    target_display TEXT    NOT NULL,
    strength       TEXT    NOT NULL CHECK (strength IN ('proven', 'inferred')),
    via            TEXT,
    module         TEXT    NOT NULL,
    path           TEXT    NOT NULL,
    line           INTEGER NOT NULL
);
CREATE INDEX entry_point_by_target ON entry_point (target_key);
CREATE INDEX entry_point_by_fact_set ON entry_point (fact_set_id);

-- Components found by an adapter, with the directory each one owns. Derived.
CREATE TABLE module (
    fact_set_id INTEGER NOT NULL REFERENCES fact_set (id) ON DELETE CASCADE,
    name        TEXT    NOT NULL,
    type        TEXT    NOT NULL,   -- module theme library language setup
    root        TEXT    NOT NULL,   -- repository-relative directory; '' when not found
    status      TEXT    NOT NULL,   -- enabled disabled unlisted missing registered
    sequence    INTEGER NOT NULL,   -- load order of modules (-1 for other components)
    path        TEXT    NOT NULL,   -- registration.php ('' when not found)
    line        INTEGER NOT NULL
);
CREATE INDEX module_by_fact_set ON module (fact_set_id);

-- What an adapter could not resolve or deliberately ignored. Derived.
CREATE TABLE issue (
    fact_set_id INTEGER NOT NULL REFERENCES fact_set (id) ON DELETE CASCADE,
    code        TEXT    NOT NULL,
    subject     TEXT    NOT NULL,
    message     TEXT    NOT NULL,
    path        TEXT    NOT NULL,
    line        INTEGER NOT NULL
);
CREATE INDEX issue_by_fact_set ON issue (fact_set_id);

CREATE TABLE snapshot (
    id           INTEGER PRIMARY KEY,
    commit_sha   TEXT    NOT NULL,
    input_hash   TEXT    NOT NULL,   -- schema, extractor and adapter versions, index settings
    content_hash TEXT    NOT NULL,   -- sha1 of the sorted (path, content_sha, source) list
    status       TEXT    NOT NULL CHECK (status IN ('building', 'complete')),
    vendor_state TEXT    NOT NULL CHECK (vendor_state IN ('none', 'tracked', 'indexed', 'unavailable', 'disabled')),
    file_count   INTEGER NOT NULL DEFAULT 0,
    created_at   INTEGER NOT NULL,
    last_used_at INTEGER NOT NULL
);
CREATE UNIQUE INDEX snapshot_complete ON snapshot (commit_sha, input_hash, content_hash) WHERE status = 'complete';

-- source: git (the commit's tree), vendor (installed vendor/ on disk), disk (an untracked
-- environment file an adapter needs, e.g. Magento's app/etc/config.php when it is git-ignored)
CREATE TABLE snapshot_file (
    snapshot_id INTEGER NOT NULL REFERENCES snapshot (id) ON DELETE CASCADE,
    path        TEXT    NOT NULL,
    content_sha TEXT    NOT NULL,
    source      TEXT    NOT NULL CHECK (source IN ('git', 'vendor', 'disk')),
    fact_set_id INTEGER REFERENCES fact_set (id),   -- NULL when no extractor handles the file
    PRIMARY KEY (snapshot_id, path)
) WITHOUT ROWID;
CREATE INDEX snapshot_file_by_fact_set ON snapshot_file (fact_set_id, snapshot_id);

-- Facts that depend on several files at once (merged framework configuration), one set per adapter.
CREATE TABLE snapshot_derived (
    snapshot_id INTEGER NOT NULL REFERENCES snapshot (id) ON DELETE CASCADE,
    adapter     TEXT    NOT NULL,
    input_hash  TEXT    NOT NULL,
    fact_set_id INTEGER NOT NULL REFERENCES fact_set (id),
    PRIMARY KEY (snapshot_id, adapter)
) WITHOUT ROWID;
CREATE INDEX snapshot_derived_by_fact_set ON snapshot_derived (fact_set_id, snapshot_id);
