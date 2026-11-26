-- QA Impact index, schema version 4: per-package vendor indexing.
--
-- When the installed vendor/ was built from another composer.lock than a revision's, the packages
-- at the same version in both lock files are still indexed. The snapshot records that as vendor
-- state 'partial', with the packages it left out (vendor_skipped, a JSON list).
--
-- Snapshots are rebuilt: the schema version is part of every snapshot's input hash, so the old
-- rows could not be reused anyway. Per-file fact sets are kept (their keys do not depend on the
-- schema version), so the next build re-lists files and re-derives adapter facts without parsing.

DROP TABLE IF EXISTS snapshot_derived;
DROP TABLE IF EXISTS snapshot_file;
DROP TABLE IF EXISTS snapshot;

CREATE TABLE snapshot (
    id             INTEGER PRIMARY KEY,
    commit_sha     TEXT    NOT NULL,
    input_hash     TEXT    NOT NULL,   -- schema, extractor and adapter versions, index settings
    content_hash   TEXT    NOT NULL,   -- sha1 of the sorted (path, content_sha, source) list
    status         TEXT    NOT NULL CHECK (status IN ('building', 'complete')),
    vendor_state   TEXT    NOT NULL CHECK (vendor_state IN ('none', 'tracked', 'indexed', 'partial', 'unavailable', 'disabled')),
    vendor_skipped TEXT    NOT NULL DEFAULT '[]',   -- partial: [{name, version, installed}] not indexed
    file_count     INTEGER NOT NULL DEFAULT 0,
    created_at     INTEGER NOT NULL,
    last_used_at   INTEGER NOT NULL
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

-- Derived fact sets of the dropped snapshots are now unreferenced; index:gc removes them.
