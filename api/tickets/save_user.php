<?php
/**
 * API Endpoint: Save (create or update) an end user
 *
 * Password is optional. Leaving it blank on create means the user is "passwordless" —
 * the same state inbound-ticket users start in. They can later claim the account via
 * the self-service portal's register flow by setting their own password.
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/tenancy.php';
require_once '../../includes/users.php';   // USER_PERSON_FIELDS, manager-loop guard
require_once '../../includes/cost_centre_assign.php';   // GH #160

header('Content-Type: application/json');

// Changes data: never on a GET, which a link on another site can send (csrf.php).
csrfRequireWriteMethod();

if (!isset($_SESSION['analyst_id'])) {
    echo json_encode(['success' => false, 'error' => 'Not authenticated']);
    exit;
}
// Either module: the one shared person editor (includes/person_editor.php) is
// opened from Tickets -> Users AND Assets -> Users. Tickets-only locked out every
// analyst who has Assets but not Tickets, on a screen that offered them Edit.
// Who may edit a given person is still decided below, by analystCanAccessUser().
requireAnyModuleAccessJson(['tickets', 'assets']);

$data = json_decode(file_get_contents('php://input'), true);
if (!$data) {
    echo json_encode(['success' => false, 'error' => 'Invalid request data']);
    exit;
}

$id            = isset($data['id']) && $data['id'] !== '' ? (int)$data['id'] : null;
$email         = strtolower(trim($data['email'] ?? ''));
$displayName   = trim($data['display_name'] ?? '');
$preferredName = trim($data['preferred_name'] ?? '');
$password      = $data['password'] ?? '';

// Company. An absent key means "don't touch it" (on update) or "work it out from
// the address" (on create); a present-but-empty one means the admin deliberately
// chose no company, i.e. this person's tickets go to triage.
$tenantSent    = array_key_exists('tenant_id', $data);
$tenantId      = ($tenantSent && $data['tenant_id'] !== '' && $data['tenant_id'] !== null)
    ? (int)$data['tenant_id'] : null;

// An address is now OPTIONAL: staff who sign in through a directory may have
// no mailbox (GitHub #47), and their sign-in name identifies them instead.
// Supplying a malformed one is still an error — blank and wrong are different.
if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    echo json_encode(['success' => false, 'error' => 'Please enter a valid email address']);
    exit;
}

// Absent means NULL, never '': '' occupies the unique index, so the SECOND
// person saved without an address would be refused as a duplicate.
$emailOrNull = $email !== '' ? $email : null;

require_once __DIR__ . '/../../includes/password_policy.php';   // the one rule for a new password
if ($password !== '' && ($why = passwordPolicyError($password))) {
    echo json_encode(['success' => false, 'error' => $why]);
    exit;
}
if ($password !== '' && strlen($password) < 8) {
    echo json_encode(['success' => false, 'error' => 'Password must be at least 8 characters']);
    exit;
}

try {
    $conn = connectToDatabase();

    // Email must be unique within users, and must not collide with an analyst account
    // Both checks are skipped when there is no address — otherwise every
    // mailbox-less person would collide with every other one.
    if ($emailOrNull !== null) {
        $analystStmt = $conn->prepare("SELECT id FROM analysts WHERE LOWER(email) = ?");
        $analystStmt->execute([$email]);
        if ($analystStmt->fetch()) {
            echo json_encode(['success' => false, 'error' => 'This email belongs to an analyst account']);
            exit;
        }

        $dupeStmt = $conn->prepare("SELECT id FROM users WHERE LOWER(email) = ? AND id != ?");
        $dupeStmt->execute([$email, $id ?? 0]);
        if ($dupeStmt->fetch()) {
            echo json_encode(['success' => false, 'error' => 'A user with this email already exists']);
            exit;
        }
        // GH #308: one owner per address - never another person's linked address either.
        require_once '../../includes/user_emails.php';
        $owner = userEmailOwner($conn, $email);
        if ($owner && $owner['kind'] === 'linked' && $owner['user_id'] !== (int)($id ?? 0)) {
            echo json_encode(['success' => false, 'error' => 'This email is linked to another person. Remove it there first, or merge the two.']);
            exit;
        }
    }

    // Where this save will ACTUALLY file the person. For a new person that is not
    // necessarily what the request said: with no tenant_id in the body at all we fall
    // back to resolveTenantForNewUser(), which maps the email domain to a company —
    // and that resolved value is the one the check below has to test.
    //
    // ⚠️ This used to read `if ($tenantSent && …)`, which meant the guard was skipped
    // entirely whenever tenant_id was simply left out. On the create path that was a
    // privilege escalation, not a gap: POST {"email":"x@companyB.com","password":"…"}
    // from an analyst scoped to company A created a portal account owned by B, with a
    // password of the attacker's choosing, that they could then sign in as. Reported by
    // Erlend Volden against the first round of these fixes — the same bug the F9 edit
    // check closed, one branch over.
    //
    // Editing with no tenant_id means "leave the company alone", so there is no
    // destination to check; creating with none means "work it out", so there is.
    $destinationTenantId = $tenantSent
        ? $tenantId
        : ($id ? null : resolveTenantForNewUser($conn, $email));

    // You can only file someone into a company you yourself can reach. This binds
    // every analyst including all-access ones: reaching both companies is not a
    // licence to move people between them by hand-crafting a request.
    //
    // ⚠️ The isMultiTenant() short-circuit is load-bearing, and matches what
    // analystCanAccessTicket()/analystCanAccessUser() do on their first line. On a
    // single-company install an ordinary analyst has no rows in analyst_tenant_access,
    // so getAccessibleTenantIds() returns [] and analystCanAccessTenant() says no to
    // everything — without this line, creating any requester at all would be refused
    // on every single-tenant install. Every other caller of that function is an
    // inherently multi-company action ("move to company", "set active company"), which
    // is why none of them needed it and this one does.
    if (isMultiTenant($conn)
        && $destinationTenantId !== null
        && !analystCanAccessTenant($conn, (int)$_SESSION['analyst_id'], $destinationTenantId)) {
        echo json_encode(['success' => false, 'error' => 'You do not have access to that company']);
        exit;
    }

    // ⚠️ ...and you can only edit someone you can already reach. The check above
    // guards where the account is going; without this one, nothing guarded where it
    // was. An analyst scoped to one company could set the email address and password
    // on another company's portal account and then sign in as them. Guarding the
    // destination alone guards nothing.
    if ($id && !analystCanAccessUser($conn, (int)$_SESSION['analyst_id'], $id)) {
        // Same answer as an id that does not exist: a scoped analyst learns nothing
        // about another company's account either way.
        echo json_encode(['success' => false, 'error' => 'User not found']);
        exit;
    }

    // The cost centre this person is charged to (GH #160): an ACTIVE one of the
    // company they will be in (no company = the Default company's), or the one they
    // already hold. Not sent: unchanged - unless they are moving company, when their
    // old company's cost centre cannot come with them, so that is refused.
    $ccSent = array_key_exists('cost_centre_id', $data) && costCentreReady($conn, 'users');
    $ccValue = null;
    if (costCentreReady($conn, 'users')) {
        $cur = ['tenant_id' => null, 'cost_centre_id' => null];
        if ($id) {
            $cq = $conn->prepare("SELECT tenant_id, cost_centre_id FROM users WHERE id = ?");
            $cq->execute([$id]);
            $cur = $cq->fetch(PDO::FETCH_ASSOC) ?: $cur;
        }
        $ccTenant = costCentreRecordTenant($conn, $tenantSent ? $tenantId : ($id ? $cur['tenant_id'] : $destinationTenantId));
        $curCc = $cur['cost_centre_id'] !== null ? (int)$cur['cost_centre_id'] : null;
        try {
            if ($ccSent) {
                $ccValue = costCentreCheck($conn, $ccTenant, $data['cost_centre_id'], $curCc);
            } elseif ($curCc !== null && $tenantSent) {
                $ct = $conn->prepare("SELECT tenant_id FROM cost_centres WHERE id = ?");
                $ct->execute([$curCc]);
                if ((int)$ct->fetchColumn() !== $ccTenant) {
                    echo json_encode(['success' => false, 'error' => "This person's cost centre belongs to their current company. Choose one of the new company's (or none) when moving them."]);
                    exit;
                }
            }
        } catch (ServiceError $e) {
            echo json_encode(['success' => false, 'error' => $e->getMessage()]);
            exit;
        }
    }

    // GH #311: where this person sits - one of the locations of the company they
    // will be in, or a shared one. Not sent: unchanged, unless they move to a
    // company that cannot use it, when it is dropped. Never directory-owned:
    // Office stays the directory's text; this is a separate field.
    require_once '../../includes/record_locations.php';
    $locSent = false;
    $locValue = null;
    if (recordLocationReady($conn, 'users')) {
        $lq = ['tenant_id' => null, 'location_id' => null];
        if ($id) {
            $lst = $conn->prepare("SELECT tenant_id, location_id FROM users WHERE id = ?");
            $lst->execute([$id]);
            $lq = $lst->fetch(PDO::FETCH_ASSOC) ?: $lq;
        }
        $locTenant = $tenantSent ? $tenantId : ($id ? ($lq['tenant_id'] !== null ? (int)$lq['tenant_id'] : null) : $destinationTenantId);
        $locTenant = $locTenant !== null ? (int)$locTenant : null;
        if (array_key_exists('location_id', $data)) {
            try {
                $locValue = recordLocationCheck($conn, $locTenant, $data['location_id']);
                $locSent = true;
            } catch (InvalidArgumentException $e) {
                echo json_encode(['success' => false, 'error' => 'Unknown location.']);
                exit;
            }
        } elseif ($id && $tenantSent && $lq['location_id'] !== null
                  && !recordLocationStillValid($conn, $locTenant, (int)$lq['location_id'])) {
            $locSent = true;   // moving company: the old company's location cannot come too
            $locValue = null;
        }
    }

    // GH #279: custom fields - the shared ones plus the company's own (System ->
    // Custom fields). Checked now, before anything is written. Never directory-owned.
    require_once '../../includes/services/record_fields.php';
    require_once '../../includes/service_context.php';
    $cfDefs = [];
    $cfValues = [];
    if (array_key_exists('custom_fields', $data) || !$id) {
        $cfTenant = $destinationTenantId ?? null;
        if ($id && !$tenantSent) {
            $ct = $conn->prepare('SELECT tenant_id FROM users WHERE id = ?');
            $ct->execute([$id]);
            $cv = $ct->fetchColumn();
            $cfTenant = $cv === false || $cv === null ? null : (int)$cv;
        } elseif ($tenantSent) {
            $cfTenant = $tenantId !== null ? (int)$tenantId : null;
        }
        $sent = $data['custom_fields'] ?? [];
        try {
            if (!is_array($sent)) throw new ServiceError('validation', 'invalid_field', 'Custom fields must be field keys and values.');
            $cfDefs = RecordFieldsService::fieldsFor($conn, 'person', $cfTenant !== null ? (int)$cfTenant : null);
            if ($cfDefs) $cfValues = RecordFieldsService::validate($conn, 'person', $cfDefs, $sent, !$id);
        } catch (ServiceError $e) {
            echo json_encode(['success' => false, 'error' => $e->getMessage()]);
            exit;
        }
    }

    // GH #398: "May also raise requests for" - checked now, before anything is written,
    // so a company the analyst cannot reach refuses the whole save rather than half of it.
    $actsFor = null;
    if (array_key_exists('acts_for', $data)) {
        require_once '../../includes/user_acts_for.php';
        if (!is_array($data['acts_for'])) { echo json_encode(['success' => false, 'error' => 'acts_for must be a list of company ids.']); exit; }
        $actsFor = array_values(array_unique(array_filter(array_map('intval', $data['acts_for']), fn($t) => $t > 0)));
        $reach = array_flip(getAccessibleTenantIds($conn, (int)$_SESSION['analyst_id']));
        foreach ($actsFor as $t) {
            if (!isset($reach[$t]) || !getTenantById($conn, $t)) {
                echo json_encode(['success' => false, 'error' => 'You can only add companies you can work in yourself.']);
                exit;
            }
        }
        if (!userActsForReady($conn)) { echo json_encode(['success' => false, 'error' => 'Run Database Verification first: "May also raise requests for" is not there yet.']); exit; }
    }

    // Is this record owned by a directory, and by WHICH KIND of directory? Both
    // halves matter: `is_managed` says somebody else maintains this person, and
    // the provider's protocol says which parts of them. An address book owns a
    // job title and a phone number; it has nowhere to keep a payroll number or a
    // reporting line, so those stay ours to fill in. Read once, here, so the
    // update block below does not have to go back to the database per field.
    $isManaged = false;
    $ownedFields = USER_DIRECTORY_OWNED;
    $managerMode = 'directory';   // GH #658: the source's sync_manager_mode
    $oldManagerId = null;
    if ($id) {
        // ⚠️ The person fields are read too, BEFORE the update, because CardDAV
        // write-back needs to know what FreeITSM held previously — that is the
        // third leg of the three-way merge that tells "I changed this" apart
        // from "somebody changed it in the address book". Read here rather than
        // after the UPDATE, which would compare the new value with itself.
        $mStmt = $conn->prepare(
            "SELECT " . userManagedSql() . " AS is_managed, p.protocol, p.carddav_write_back, u.display_name,
                    u.job_title, u.department, u.office, u.phone, u.mobile, u.manager_id,
                    " . userManagerModeSql($conn, 'p') . " AS manager_mode
               FROM users u
          LEFT JOIN auth_providers p ON p.id = u.auth_provider_id
              WHERE u.id = ?"
        );
        $mStmt->execute([$id]);
        $mRow = $mStmt->fetch(PDO::FETCH_ASSOC) ?: [];
        $isManaged = (int)($mRow['is_managed'] ?? 0) === 1;
        $managerMode = userManagerModeClean($mRow['manager_mode'] ?? null);
        $oldManagerId = isset($mRow['manager_id']) && $mRow['manager_id'] !== null ? (int)$mRow['manager_id'] : null;
        $ownedFields = userDirectoryOwnedFields(
            $mRow['protocol'] ?? null,
            (int)($mRow['carddav_write_back'] ?? 0) === 1,
            $managerMode
        );
    }

    // A manager chain that loops would make any code walking it to find an
    // approver walk forever. The database cannot express this, so it is checked
    // here — on create too, where $id is 0 and only a self-reference is possible.
    if (array_key_exists('manager_id', $data)) {
        $mgr = userPersonFieldValue('manager_id', $data['manager_id']);
        // TRAP: with portal managers on and "AD manager = manager", this field IS a management
        // line - the manager sees the person's tickets on the portal. Tickets -> Managers says who
        // may set lines up (administrators, by default), and that answer holds here too, or any
        // analyst who can edit people could hand a portal user somebody else's tickets.
        require_once __DIR__ . '/../../includes/managers.php';
        $ms = managersSettings($conn);
        if ($ms['enabled'] === '1' && $ms['directory'] === '1' && $mgr !== $oldManagerId && !managerLinesEditable($conn)) {
            echo json_encode(['success' => false, 'error' => 'Only administrators can change management lines, and a person\'s manager is one here (Tickets -> Managers).']);
            exit;
        }
        if ($mgr !== null) {
            // 🔴 The manager must be somebody THIS ANALYST CAN ALREADY REACH.
            //
            // This used to be a bare `SELECT id FROM users WHERE id = ?`, which
            // proved existence across the whole install. Two problems, and the
            // second is the one that bites:
            //
            //  - An analyst scoped to one company could set any person's manager
            //    to anybody on the install, by id. The picker on the users
            //    screen only ever offers people in scope, but a dropdown is a
            //    convenience and never the guard.
            //  - The manager's display name is then rendered on the Assets
            //    people screen, so a write nobody could see turned into a read
            //    across a company boundary. Both halves are closed in this
            //    release; either alone would have left it exploitable.
            //
            // ⚠️ BOTH checks, not just the access one. analystCanAccessUser()
            // short-circuits to `true` on a single-company install, so relying
            // on it alone would drop the existence check for the majority of
            // installs — a bogus id would reach the database and come back as a
            // raw foreign-key error instead of a sentence.
            //
            // ⚠️ And both give the SAME answer. A distinct "that manager does
            // not exist" would be an enumeration oracle: post ids until the
            // message changes and you have learned which people exist in
            // companies you cannot see.
            $exists = $conn->prepare("SELECT id FROM users WHERE id = ?");
            $exists->execute([$mgr]);
            $mgrExists = (bool)$exists->fetch();
            if (!$mgrExists
                || !analystCanAccessUser($conn, (int)$_SESSION['analyst_id'], (int)$mgr)) {
                echo json_encode(['success' => false, 'error' => 'That manager does not exist']);
                exit;
            }
            if (!userManagerIsSafe($conn, (int)($id ?? 0), (int)$mgr)) {
                echo json_encode([
                    'success' => false,
                    'error'   => 'That would make the reporting line loop back on itself',
                ]);
                exit;
            }
        }
    }

    if ($id) {
        // ⚠️ An UPDATE used to write email, display_name and preferred_name
        // unconditionally, so a request that simply did not mention a field WIPED it —
        // absent read as "" read as NULL. Sending {"id":143,"display_name":"..."} silently
        // deleted that person's email address, and for a portal account the address is
        // how they sign in, so it deleted their access too. tenant_id already got this
        // right with array_key_exists ("absent means don't touch"); the other three now
        // follow the same rule. Found by tripping over it while testing the F9 fix.
        $sets = [];
        $args = [];
        if (array_key_exists('email', $data))          { $sets[] = 'email = ?';          $args[] = $emailOrNull; }
        if (array_key_exists('display_name', $data))   { $sets[] = 'display_name = ?';   $args[] = $displayName ?: null; }
        if (array_key_exists('preferred_name', $data)) { $sets[] = 'preferred_name = ?'; $args[] = $preferredName ?: null; }
        if ($password !== '')                          { $sets[] = 'password_hash = ?';  $args[] = password_hash($password, PASSWORD_BCRYPT); }
        if ($tenantSent)                               { $sets[] = 'tenant_id = ?';      $args[] = $tenantId; }
        if ($ccSent)                                   { $sets[] = 'cost_centre_id = ?'; $args[] = $ccValue; }
        if ($locSent)                                  { $sets[] = 'location_id = ?';    $args[] = $locValue; }

        // The person fields, same "absent means don't touch" rule as above.
        // ⚠️ Directory-owned ones are refused outright on a MANAGED record rather
        // than accepted and then overwritten by the next sync — a save that
        // silently does nothing is worse than one that says no.
        foreach (USER_PERSON_FIELDS as $f) {
            if (!array_key_exists($f, $data)) continue;
            if ($isManaged && in_array($f, $ownedFields, true)) {
                echo json_encode([
                    'success' => false,
                    'error'   => 'This person is kept up to date from a directory, so ' . $f
                               . ' cannot be edited here. Change it in the directory instead.',
                ]);
                exit;
            }
            $sets[] = "$f = ?";
            $args[] = userPersonFieldValue($f, $data[$f]);
        }
        // Active/inactive. Stamps deactivated_datetime in the same statement so
        // "who left this month" is answerable without a second write to miss.
        if (array_key_exists('is_active', $data)) {
            // Shared with Starters & leavers' "Mark as left" (includes/users.php).
            array_push($sets, ...userActiveSets(!empty($data['is_active'])));
        }
        // Discussion #330 / GH #572: "Never appear in portal lookups". Not a directory field.
        if (array_key_exists('portal_lookup_hidden', $data) && userPortalLookupHiddenReady($conn)) {
            $sets[] = 'portal_lookup_hidden = ?';
            $args[] = !empty($data['portal_lookup_hidden']) ? 1 : 0;
        }

        if ($sets) {
            $args[] = $id;
            $conn->prepare("UPDATE users SET " . implode(', ', $sets) . " WHERE id = ?")->execute($args);
            if ($password !== '') {   // a new password ends the old ways in
                require_once __DIR__ . '/../../includes/credentials_changed.php';
                credentialsChanged($conn, 'user', (int)$id, false);
            }
        }
        // GH #658: on a person a directory imports, a manager set by hand under 'Keep the one
        // set by hand' is protected from the import. Only when it actually changed - saving the
        // dialog with the directory's manager untouched protects nothing.
        if ($isManaged && $managerMode === USER_MANAGER_KEEP_MANUAL && array_key_exists('manager_id', $data)
            && userPersonFieldValue('manager_id', $data['manager_id']) !== $oldManagerId) {
            userManagerProtect($conn, (int)$id, true, (int)$_SESSION['analyst_id']);
        }
        // ...and "Follow the directory" hands it back: the directory's last-recorded manager now
        // (if it is still safe), otherwise at the next import.
        if ($isManaged && !empty($data['manager_follow_directory'])) {
            $prot = userManagerProtection($conn, (int)$id);
            userManagerProtect($conn, (int)$id, false);
            $back = $prot['reported_manager_id'] ?? null;
            if ($back !== null && $back !== (int)$id && userManagerIsSafe($conn, (int)$id, $back)) {
                $conn->prepare('UPDATE users SET manager_id = ? WHERE id = ?')->execute([$back, $id]);
            }
        }
        if ($cfValues) RecordFieldsService::write($conn, ActorContext::fromSession($conn), 'person', (int)$id, $cfDefs, $cfValues);   // GH #279
        if ($actsFor !== null) userActsForSet($conn, (int)$_SESSION['analyst_id'], (int)$id, $actsFor);   // GH #398

        // --- CardDAV write-back -------------------------------------------
        //
        // 🔴 AFTER the local save, and it can never undo it. FreeITSM's own
        // record is the thing the analyst asked to change; an address book that
        // is unreachable, read-only or holding a newer value is a fact to report,
        // not a reason to throw their edit away. So this is reported alongside a
        // successful save and never turns one into a failure.
        //
        // Returns immediately for the overwhelming majority of saves — anybody
        // who is not a contact from an address book with write-back switched on.
        // ⚠️ Offers everything that was saved and lets cardDavPushPersonChanges()
        // pick what a vCard can hold. NOT `$ownedFields` — that list is EMPTY
        // once write-back is on, which is the point of it, so iterating it here
        // would find nothing to push and the feature would silently do nothing.
        $writeBack = ['attempted' => false];
        if ($isManaged) {
            $changed = [];
            foreach (USER_PERSON_FIELDS as $f) {
                if (array_key_exists($f, $data)) $changed[$f] = userPersonFieldValue($f, $data[$f]);
            }
            if ($changed) {
                require_once '../../includes/carddav_write.php';
                $writeBack = cardDavPushPersonChanges(
                    $conn, (int)$id, $changed, $mRow, (int)($_SESSION['analyst_id'] ?? 0) ?: null
                );
            }
        }

        $response = ['success' => true, 'id' => $id, 'message' => 'User updated'];
        // Only ever mentioned when a write was actually tried, so an ordinary
        // save carries no new keys and nothing downstream has to learn about a
        // feature it does not use.
        if (!empty($writeBack['attempted'])) {
            $response['address_book'] = [
                'ok'       => (bool)$writeBack['ok'],
                'conflict' => (bool)$writeBack['conflict'],
                'changed'  => $writeBack['changed'],
                'error'    => $writeBack['error'],
            ];
        }
        echo json_encode($response);
    } else {
        $hash = $password !== '' ? password_hash($password, PASSWORD_BCRYPT) : null;
        // Not told a company → pre-filled from the address so a new install doesn't
        // start with every requester blank. Freemail stays blank by design. Resolved
        // once, above, so the value written here is the same one that was authorised.
        $cols = ['email', 'display_name', 'preferred_name', 'password_hash', 'tenant_id'];
        $vals = [$emailOrNull, $displayName ?: null, $preferredName ?: null, $hash, $destinationTenantId];
        foreach (USER_PERSON_FIELDS as $f) {
            if (!array_key_exists($f, $data)) continue;
            $cols[] = $f;
            $vals[] = userPersonFieldValue($f, $data[$f]);
        }
        if ($ccSent) { $cols[] = 'cost_centre_id'; $vals[] = $ccValue; }
        if ($locSent) { $cols[] = 'location_id'; $vals[] = $locValue; }
        // is_active defaults to 1 in the schema; a create is never a deactivation.
        $ph = implode(', ', array_fill(0, count($cols), '?'));
        $stmt = $conn->prepare("INSERT INTO users (" . implode(', ', $cols) . ", created_at) VALUES ($ph, UTC_TIMESTAMP())");
        $stmt->execute($vals);
        $newId = (int)$conn->lastInsertId();
        if ($cfValues) RecordFieldsService::write($conn, ActorContext::fromSession($conn), 'person', $newId, $cfDefs, $cfValues);   // GH #279
        if ($actsFor) userActsForSet($conn, (int)$_SESSION['analyst_id'], $newId, $actsFor);   // GH #398
        echo json_encode(['success' => true, 'id' => $newId, 'message' => 'User created']);
    }

} catch (Exception $e) {
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
