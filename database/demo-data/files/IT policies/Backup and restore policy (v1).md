# Backup and restore policy

Version 1.

| What | How often | Kept for |
|---|---|---|
| File servers | Nightly | 30 days, then monthly for a year |
| Databases | Every 4 hours | 14 days |
| Microsoft 365 mail and OneDrive | Daily | 1 year |

- A restore is tested every quarter.
- File servers keep 5% of each volume for shadow copies.
- Backups are copied off site every night.
