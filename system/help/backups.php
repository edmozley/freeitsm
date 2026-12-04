<?php
/**
 * System Help — Backups.
 */
require __DIR__ . '/_init.php';
$helpSlug = 'backups';
require __DIR__ . '/_top.php';
?>
<!-- 1. What is backed up -->
<div class="help-section" id="overview">
    <div class="help-section-header"><?php echo helpSectionNum('overview'); ?>
        <div>
            <h3>What is backed up</h3>
            <p>Everything FreeITSM needs to come back after the server is lost, in one backup:</p>
        </div>
    </div>
    <ul>
        <li><strong>The database</strong>, every table, taken at a single moment so it is consistent. All settings are in it.</li>
        <li><strong>Every stored file</strong>: ticket and change attachments, documents, everything in Files (wherever Files keeps them, including S3-compatible storage), recordings, course content, RFP uploads, branding, label fonts, form images and war room files.</li>
        <li><strong>The encryption key</strong>, without which the passwords and API keys in the database cannot be read.</li>
    </ul>
    <p>Temporary files (uploads in progress, asset import files, recordings not yet attached to a ticket) and Files offline copies are left out; they are not needed to restore.</p>
    <p>Each kind of file is backed up from wherever it is kept, and restored to wherever it is kept on the install you restore to.</p>
    <p>Files are stored once: a file already in an earlier backup is not uploaded again, so after the first backup each one only sends what is new. Every backup still holds everything.</p>
</div>

<!-- 2. Target -->
<div class="help-section" id="target">
    <div class="help-section-header"><?php echo helpSectionNum('target'); ?>
        <div>
            <h3>Where backups go</h3>
        </div>
    </div>
    <p>Choose a <strong>folder on the server</strong> (best a mounted NAS or a second disk) or an <strong>S3-compatible bucket</strong> (Amazon S3, Backblaze B2, Wasabi, Cloudflare R2, MinIO and others). The bucket has its own settings, separate from Files storage, so backups can live somewhere else entirely - which is the point of a backup.</p>
    <p><strong>Test</strong> writes a small file, reads it back, lists it and deletes it. A location must pass before it can be saved. A folder inside FreeITSM itself is refused.</p>
    <div class="help-note">Changing the location does not move existing backups: they stay where they are and can still be restored from there with the command below.</div>
</div>

<!-- 3. Passphrase -->
<div class="help-section" id="passphrase">
    <div class="help-section-header"><?php echo helpSectionNum('passphrase'); ?>
        <div>
            <h3>The passphrase</h3>
        </div>
    </div>
    <p>Everything in a backup is encrypted. Someone who can read the bucket or folder sees only how many objects there are and their sizes - no names, no contents.</p>
    <p>The passphrase you set unlocks the backups. FreeITSM does <strong>not</strong> store it: scheduled backups only need a public key, so they run unattended, while restoring and verifying ask for the passphrase. Changing it gives backups made from then on new keys: the new passphrase opens every backup, old and new, but the old passphrase opens <strong>nothing made after the change</strong>. It still opens the backups made before the change, and the stored files those hold (also where a newer backup reuses them) - so if the old passphrase may have leaked, delete those older backups from the backup location once newer ones exist.</p>
    <div class="help-note warn"><strong>Losing the passphrase loses every backup.</strong> Nobody can recover it. Keep it in a password manager or a safe, away from this server.</div>
</div>

<!-- 4. Schedule -->
<div class="help-section" id="schedule">
    <div class="help-section-header"><?php echo helpSectionNum('schedule'); ?>
        <div>
            <h3>Schedule &amp; retention</h3>
        </div>
    </div>
    <p>Backups run every day or every week at the time you choose, in this install's time zone, as the background job <em>Backups</em> (System &rarr; Background jobs shows each run). <strong>Start</strong>, beside the list of backups, starts one at once. The first backup of a large install can take hours; it carries on until it is done, and if it is interrupted the next one picks up where it stopped.</p>
    <p>After each successful backup, the oldest ones beyond the number you keep are removed, along with stored files no remaining backup needs. A backup that fails is listed with the reason.</p>
</div>

<!-- 5. Who can use this page, and who is told -->
<div class="help-section" id="access">
    <div class="help-section-header"><?php echo helpSectionNum('access'); ?>
        <div>
            <h3>Who can use this page, and who is told</h3>
        </div>
    </div>
    <p>Administrators, and anyone given the <strong>Storage and backups</strong> permission (System &rarr; Roles, with the Files permissions) who can open Files. It is marked sensitive, because whoever holds it can send a copy of every file to a bucket of their choosing, and it is granted only on its own: <em>Manage everything in Files</em> does not include it. Holders can change where backups go, the passphrase (they must know the current one) and the schedule, start a backup and verify one. The <strong>first</strong> passphrase is set by an administrator, because it decides who can open every backup - and a backup holds the whole database and the encryption key, not just the files. Restoring stays with administrators.</p>
    <p>Each of these people gets a bell and an email (when a mailbox can send) when:</p>
    <ul>
        <li>where backups go changes, the passphrase is set or changed, or the schedule changes (scheduled backups switched off included);</li>
        <li>a backup fails, or Verify finds a problem.</li>
    </ul>
    <p>Never the person who made the change, and never for a backup that worked. Each can be switched off in Preferences.</p>
    <p>While something is wrong - the last backup failed, there has been none within its schedule plus a day, the last Verify failed, or no backup has ever been verified - Watchtower shows a <strong>Backups</strong> card to the same people. It goes once that is put right.</p>
</div>

<!-- 6. Verify -->
<div class="help-section" id="verify">
    <div class="help-section-header"><?php echo helpSectionNum('verify'); ?>
        <div>
            <h3>Verifying a backup</h3>
        </div>
    </div>
    <p>Every backup checks, before it is marked OK, that everything it refers to is on the target at the right size. <strong>Verify</strong> goes further: with the passphrase, it decrypts the whole backup and checks every file against its checksum, without changing anything. The result is shown on the backup's row. Doing this now and then proves the backups can actually be restored.</p>
    <p>It also reads the database copy through to its end record, so a copy cut off part way is never taken for a whole one.</p>
</div>

<!-- 7. Restore -->
<div class="help-section" id="restore">
    <div class="help-section-header"><?php echo helpSectionNum('restore'); ?>
        <div>
            <h3>Restoring</h3>
        </div>
    </div>
    <p>Restoring is done from the command line with <code>scripts/backup_restore.php</code>. It asks where the backups are, which one, and the passphrase, then restores the encryption key, the database and every file, and runs Database Verification. It only needs the backup location and the passphrase - nothing from the old server.</p>
    <h4>With Docker</h4>
    <ol>
        <li>Set up a new install with the same <code>docker-compose.yml</code>, and add <code>FREEITSM_SCHEDULER=0</code> to the app's environment so no background job runs during the restore.</li>
        <li><code>docker compose up -d</code></li>
        <li><code>docker compose exec app php scripts/backup_restore.php</code></li>
        <li>Remove <code>FREEITSM_SCHEDULER=0</code>, <code>docker compose up -d</code> again, and sign in as before.</li>
    </ol>
    <h4>Without Docker</h4>
    <ol>
        <li>Install FreeITSM, write <code>db_config.php</code> and create an empty database.</li>
        <li><code>php scripts/backup_restore.php</code></li>
        <li>Set up the scheduled task (<code>cron/run.php</code>) and sign in.</li>
    </ol>
    <p>It refuses to overwrite a database that is in use, or a different encryption key that install may need, unless you add <code>--force</code>. <code>--help</code> lists every option, including restoring into a scratch database to try a backup out.</p>
    <h4>What happens to passwords and other secrets</h4>
    <p>Mailbox passwords, API keys, integration secrets and the like are kept in the database, encrypted with this install's encryption key. A backup holds that key too, sealed so that only the backup passphrase opens it - someone with only the bucket or folder cannot read it. A restore puts the key back with the database, so every secret works again exactly as it was when the backup was made: one changed since then is back to its old value, and the key that was on the server before is replaced.</p>
    <div class="help-note">After a restore, scheduled backups are <strong>off</strong> on the restored install, so a trial restore can never remove the original install's backups. Turn them back on here when this is the install you are keeping.</div>
</div>
<?php require __DIR__ . '/_bottom.php'; ?>
