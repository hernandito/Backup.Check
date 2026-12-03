# Backup Check

> **Built for one specific server.** This plugin, its catalog and its backup scripts are tailored to my own unRAID setup: its shares, drives and User Scripts. It is **not intended for general use**, and installing it on another server is not recommended.

A read-only unRAID dashboard (Tools → Backup Check) showing, for each kind of data, when it was last backed up, every copy and the drive it is on, how far back it can be restored, and each backup run's results and changed files. It never runs, changes or deletes a backup.

<p align="center">
  <a href="https://www.buymeacoffee.com/hernandito" target="_blank"><img src="https://cdn.buymeacoffee.com/buttons/v2/default-yellow.png" alt="Buy Me a Coffee" width="122" height="34"></a>
</p>

## Layout

| Path | What it is |
| --- | --- |
| `backupcheck.plg` | The plugin installer |
| `BackupCheck.*`, `api.php`, `include/` | The page and its data collector |
| `catalog.default.json` | Describes this server's data, backup jobs and drives |
| `scripts/` | This server's backup scripts and their shared library (`backup-lib.sh`) |
| `tools/update-md5.php` | Refreshes the file checksums in the `.plg` for a release |

The database password is not stored here: the MySQL scripts hold the placeholder `__MARIADB_PASSWORD__`, filled in on the server when a script is installed.

## Releasing

1. Bump `&version;` in `backupcheck.plg` and add a `###<version>` entry at the top of `<CHANGES>`.
2. Commit and push.

GitHub's **release** workflow (`.github/workflows/release.yml`) then refreshes every MD5 in the `.plg`, commits it if anything changed, and creates and pushes the version tag. If it committed, pull once before your next push. It stops with an error if the newest release notes don't match the version. `php tools/update-md5.php` still works locally but is no longer needed.
