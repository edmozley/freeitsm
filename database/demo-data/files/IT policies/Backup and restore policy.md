# Backup and restore policy

Version 2 - shadow copy storage increased after problem PRB "Nightly backup of FS01 fails about twice a week".

| What | How often | Kept for |
|---|---|---|
| File servers | Nightly | 30 days, then monthly for a year |
| Databases | Every 4 hours | 14 days |
| Microsoft 365 mail and OneDrive | Daily | 1 year |

- A restore is tested every quarter, and the result recorded as a change.
- File servers keep 15% of each volume for shadow copies (was 5%).
- Backups are copied off site every night.
