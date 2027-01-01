# Personal-data privacy contributor opt-out

## Decision

The search package does not register a Core privacy exporter and eraser, although its migrations create a user_agent_hash column.

## Reason

Search logs hold no trace of who searched: the address and browser columns stay empty. Rows from before that hold hashes, not findable by email or account, until they are cleaned up.
