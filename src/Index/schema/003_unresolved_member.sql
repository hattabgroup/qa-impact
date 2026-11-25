-- QA Impact index, schema version 3 (Stage 6: impact analysis).
--
-- The impact tracer asks "which unresolved call sites call a method named X?" to report possible
-- callers it could not prove. Method names are case-insensitive in PHP, hence the lower() index.

CREATE INDEX unresolved_by_member ON unresolved (lower(member));
