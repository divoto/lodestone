# Commands

`{index}` is a name from `indexes` in `config/lodestone.php`. Every command ends with an error code when something failed.

## vector:install

Downloads and checks the sqlite-vector binary.

| Option | |
| --- | --- |
| `--release=` | Another version of sqlite-vector than the tested one |
| `--checksum=` | The SHA-256 of its archive. Required with `--release`. |
| `--path=` | Another folder. Set `LODESTONE_EXTENSION_PATH` to use it. |
| `--force` | Download even if the binary is there |

## vector:doctor

Checks the setup and says how to fix problems.

| Option | |
| --- | --- |
| `--connection=` | Check only this connection |

## vector:build {index}

Builds a new file and checks it.

| Option | |
| --- | --- |
| `--swap` | Put it live when it is ready |
| `--fresh` | Embed everything again, not only what changed |
| `--output=` | Move the finished file here instead, for another machine |
| `--batch=64` | Texts in one embedding request |
| `--concurrency=1` | Requests at the same time |

## vector:swap {index}

Puts a finished build live.

| Option | |
| --- | --- |
| `--rollback` | Go back to the previous file |
| `--force` | Replace the live file even if it changed after the build began. Those changes are lost. |

## vector:ingest {index}

Updates a writable index in place.

| Option | |
| --- | --- |
| `--prune` | Delete what the source no longer has |
| `--queue` | Embed in queued jobs |
| `--dry-run` | Show what would happen |
| `--limit=` | Read only the first records. Cannot be combined with `--prune`. |
| `--batch=64` | Texts in one embedding request |
| `--concurrency=1` | Requests at the same time |

## vector:quantize {index}

Makes searches fast again after an update in place.

| Option | |
| --- | --- |
| `--qtype=` | Instead of `quantize.qtype` in the config |
| `--max-memory=` | Instead of `quantize.max_memory`, for example `30MB` |

## vector:status

Shows the size, model and state of every index.

| Option | |
| --- | --- |
| `--json` | For scripts |

Add `-v` to `vector:build` or `vector:ingest` to see progress.
