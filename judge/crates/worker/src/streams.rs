//! Redis Streams operations used by the worker (docs/architecture/submission-flow.md).
//! Raw commands with explicit reply parsing: the few calls we need, nothing implicit.

use redis::{Connection, Value};

pub const GROUP: &str = "judges";
pub const JOB_STREAMS: [&str; 3] = ["jobs.contest", "jobs.practice", "jobs.rejudge"];
pub const RESULTS: &str = "results";
pub const PROGRESS: &str = "progress";
pub const DEAD: &str = "jobs.dead";
/// The progress stream is lossy: only the latest events matter, so it is trimmed (approximately).
pub const PROGRESS_MAXLEN: u64 = 10_000;

#[derive(Debug, Clone, PartialEq, Eq)]
pub struct Entry {
    pub stream: String,
    pub id: String,
    /// The `payload` field; `None` if the entry was deleted or has no payload.
    pub payload: Option<Vec<u8>>,
}

fn text(v: &Value) -> Option<String> {
    match v {
        Value::BulkString(b) => String::from_utf8(b.clone()).ok(),
        Value::SimpleString(s) => Some(s.clone()),
        _ => None,
    }
}

fn int(v: &Value) -> Option<i64> {
    match v {
        Value::Int(i) => Some(*i),
        other => text(other).and_then(|s| s.parse().ok()),
    }
}

/// `[id, [field, value, ...]]` → Entry.
fn entry(stream: &str, v: &Value) -> Option<Entry> {
    let Value::Array(parts) = v else { return None };
    let id = text(parts.first()?)?;
    let payload = match parts.get(1) {
        Some(Value::Array(fields)) => fields.chunks(2).find_map(|kv| match kv {
            [k, Value::BulkString(val)] if text(k).as_deref() == Some("payload") => Some(val.clone()),
            _ => None,
        }),
        _ => None,
    };
    Some(Entry {
        stream: stream.into(),
        id,
        payload,
    })
}

/// Parses an XREADGROUP reply (RESP2 array or RESP3 map) into entries.
fn read_reply(v: &Value) -> Vec<Entry> {
    let pairs: Vec<(String, &Value)> = match v {
        Value::Array(streams) => streams
            .iter()
            .filter_map(|s| match s {
                Value::Array(p) if p.len() == 2 => Some((text(&p[0])?, &p[1])),
                _ => None,
            })
            .collect(),
        Value::Map(m) => m.iter().filter_map(|(k, v)| Some((text(k)?, v))).collect(),
        _ => vec![],
    };
    let mut out = Vec::new();
    for (stream, entries) in pairs {
        if let Value::Array(es) = entries {
            out.extend(es.iter().filter_map(|e| entry(&stream, e)));
        }
    }
    out
}

/// Creates the consumer group on every stream it reads (from the beginning, so jobs published before
/// the first worker started are not skipped). Existing groups are left alone.
pub fn ensure_groups(con: &mut Connection) -> redis::RedisResult<()> {
    for stream in JOB_STREAMS {
        let r: redis::RedisResult<Value> = redis::cmd("XGROUP")
            .arg("CREATE")
            .arg(stream)
            .arg(GROUP)
            .arg("0")
            .arg("MKSTREAM")
            .query(con);
        match r {
            Ok(_) => {}
            Err(e) if e.code() == Some("BUSYGROUP") => {}
            Err(e) => return Err(e),
        }
    }
    Ok(())
}

/// XREADGROUP COUNT 1 over `streams`. `id` is `>` for new entries or `0` for this consumer's own pending ones.
/// `block_ms = None` returns at once.
pub fn read(
    con: &mut Connection,
    consumer: &str,
    streams: &[&str],
    id: &str,
    block_ms: Option<u64>,
) -> redis::RedisResult<Option<Entry>> {
    let mut cmd = redis::cmd("XREADGROUP");
    cmd.arg("GROUP").arg(GROUP).arg(consumer).arg("COUNT").arg(1);
    if let Some(ms) = block_ms {
        cmd.arg("BLOCK").arg(ms);
    }
    cmd.arg("STREAMS");
    for s in streams {
        cmd.arg(*s);
    }
    for _ in streams {
        cmd.arg(id);
    }
    let v: Value = cmd.query(con)?;
    Ok(read_reply(&v).into_iter().next())
}

/// XAUTOCLAIM one entry idle for at least `min_idle_ms` from any consumer of the group.
pub fn autoclaim(
    con: &mut Connection,
    stream: &str,
    consumer: &str,
    min_idle_ms: u64,
) -> redis::RedisResult<Option<Entry>> {
    let v: Value = redis::cmd("XAUTOCLAIM")
        .arg(stream)
        .arg(GROUP)
        .arg(consumer)
        .arg(min_idle_ms)
        .arg("0-0")
        .arg("COUNT")
        .arg(1)
        .query(con)?;
    let Value::Array(parts) = v else { return Ok(None) };
    let Some(Value::Array(entries)) = parts.get(1) else {
        return Ok(None);
    };
    Ok(entries.iter().find_map(|e| entry(stream, e)))
}

/// How many times the entry has been delivered (XPENDING); 0 if it is no longer pending.
pub fn deliveries(con: &mut Connection, stream: &str, id: &str) -> redis::RedisResult<u64> {
    let v: Value = redis::cmd("XPENDING")
        .arg(stream)
        .arg(GROUP)
        .arg(id)
        .arg(id)
        .arg(1)
        .query(con)?;
    Ok(match v {
        Value::Array(rows) => rows
            .first()
            .and_then(|r| match r {
                Value::Array(f) => f.get(3).and_then(int),
                _ => None,
            })
            .map_or(0, |n| n.max(0) as u64),
        _ => 0,
    })
}

/// Resets the idle time of our own pending entry without re-delivering it (heartbeat).
pub fn touch(con: &mut Connection, stream: &str, consumer: &str, id: &str) -> redis::RedisResult<()> {
    redis::cmd("XCLAIM")
        .arg(stream)
        .arg(GROUP)
        .arg(consumer)
        .arg(0)
        .arg(id)
        .arg("JUSTID")
        .query::<Value>(con)
        .map(drop)
}

/// Publishes the result and acknowledges the job in one MULTI/EXEC: either both happen or neither.
pub fn publish_and_ack(con: &mut Connection, result: &[u8], job: &Entry) -> redis::RedisResult<()> {
    redis::pipe()
        .atomic()
        .cmd("XADD")
        .arg(RESULTS)
        .arg("*")
        .arg("payload")
        .arg(result)
        .ignore()
        .cmd("XACK")
        .arg(&job.stream)
        .arg(GROUP)
        .arg(&job.id)
        .ignore()
        .query::<()>(con)
}

/// Dead letter: keeps the job for inspection, publishes the failed result and acknowledges, atomically.
pub fn dead_letter(con: &mut Connection, job: &Entry, deliveries: u64, result: &[u8]) -> redis::RedisResult<()> {
    redis::pipe()
        .atomic()
        .cmd("XADD")
        .arg(DEAD)
        .arg("*")
        .arg("stream")
        .arg(&job.stream)
        .arg("id")
        .arg(&job.id)
        .arg("deliveries")
        .arg(deliveries)
        .arg("payload")
        .arg(job.payload.as_deref().unwrap_or_default())
        .ignore()
        .cmd("XADD")
        .arg(RESULTS)
        .arg("*")
        .arg("payload")
        .arg(result)
        .ignore()
        .cmd("XACK")
        .arg(&job.stream)
        .arg(GROUP)
        .arg(&job.id)
        .ignore()
        .query::<()>(con)
}

/// Acknowledges without a result (entry deleted from the stream before we could read it).
pub fn ack(con: &mut Connection, job: &Entry) -> redis::RedisResult<()> {
    redis::cmd("XACK")
        .arg(&job.stream)
        .arg(GROUP)
        .arg(&job.id)
        .query::<Value>(con)
        .map(drop)
}

pub fn progress(con: &mut Connection, payload: &[u8]) -> redis::RedisResult<()> {
    redis::cmd("XADD")
        .arg(PROGRESS)
        .arg("MAXLEN")
        .arg("~")
        .arg(PROGRESS_MAXLEN)
        .arg("*")
        .arg("payload")
        .arg(payload)
        .query::<Value>(con)
        .map(drop)
}

#[cfg(test)]
mod tests {
    use super::*;

    fn bulk(s: &str) -> Value {
        Value::BulkString(s.as_bytes().to_vec())
    }

    #[test]
    fn parses_resp2_xreadgroup_replies() {
        let v = Value::Array(vec![Value::Array(vec![
            bulk("jobs.practice"),
            Value::Array(vec![Value::Array(vec![
                bulk("1-0"),
                Value::Array(vec![bulk("payload"), bulk("{}")]),
            ])]),
        ])]);
        assert_eq!(
            read_reply(&v),
            vec![Entry {
                stream: "jobs.practice".into(),
                id: "1-0".into(),
                payload: Some(b"{}".to_vec())
            }]
        );
    }

    #[test]
    fn deleted_entries_have_no_payload() {
        let v = Value::Array(vec![Value::Array(vec![
            bulk("jobs.contest"),
            Value::Array(vec![Value::Array(vec![bulk("2-0"), Value::Nil])]),
        ])]);
        assert_eq!(read_reply(&v)[0].payload, None);
        assert_eq!(read_reply(&Value::Nil), Vec::<Entry>::new());
    }
}
