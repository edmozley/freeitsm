<?php
/** Forms help - attaching files to a form, the File upload question (#625, discussion #600). */
$helpTopic = 'files';
require __DIR__ . '/_top.php';
?>

<?php helpSection('what', 'The File upload question',
    'A question where the person filling the form in attaches files - a quote, a signed approval, a screenshot.'); ?>
    <p>Add a <strong>File upload</strong> question from the Add menu, like any other question. On the portal (or when an analyst fills the form in) it shows an <strong>Add files</strong> button; each file chosen is listed with its size and a <strong>Remove</strong> link, and goes with the form when it is sent.</p>
    <p>A form can have several File upload questions, each with its own label: <em>The approved quote</em>, <em>A photo of the old laptop</em>. Tick <strong>Required</strong> and the form cannot be sent without at least one file there. Conditions work on it like any other question.</p>
<?php helpSectionEnd(); ?>

<?php helpSection('settings', 'Its settings',
    'Each File upload question has four, all on the question in the designer.'); ?>
    <div class="help-table">
        <table>
            <thead><tr><th>Setting</th><th>Choices</th><th>Default</th></tr></thead>
            <tbody>
                <tr><td>How many files</td><td>1 to 10</td><td>1</td></tr>
                <tr><td>Which kinds</td><td>Any kind this install accepts, documents, PDF only, pictures, or spreadsheets</td><td>Any kind this install accepts</td></tr>
                <tr><td>Largest file (MB)</td><td>Up to the install's own limit; 0 = that limit</td><td>0</td></tr>
                <tr><td>Copy the files to the ticket or task the form raises</td><td>On or off</td><td>On</td></tr>
            </tbody>
        </table>
    </div>
    <div class="help-note">
        <strong>A question can narrow the install's rules, never widen them.</strong> The kinds and the size come from System &rarr; Security &rarr; Attachments; a question can only pick fewer kinds or a smaller size. Every file is checked when it arrives, the same as an emailed attachment: its type, that its content matches its name, and its size.
    </div>
<?php helpSectionEnd(); ?>

<?php helpSection('after', 'Where the files go',
    'They stay with the request, and are copied to the ticket or task it raises.'); ?>
    <ul>
        <li><strong>The submission</strong> keeps them. In <strong>Submissions</strong> the list shows each answer's file names, and the details open each file. The PDF of a submission lists the names.</li>
        <li><strong>A ticket</strong> raised from the form (on submit, or once it is approved) has the files on its first message, in its <strong>Attachments</strong> list - and the requester sees them on the request in the portal.</li>
        <li><strong>A task</strong> made by <em>Create a task</em> has them among its documents.</li>
        <li>Untick <strong>Copy the files</strong> on a question to keep its files on the submission only.</li>
        <li>Approvers, workflows and the ticket's description read the answer as the file names: <code>{{submission.fields.The approved quote}}</code> gives <em>Quote-Q4471.pdf, Laptop spec.txt</em>.</li>
    </ul>
<?php helpSectionEnd(); ?>

<?php helpSection('limits', 'Good to know',
    'What this first version does not do.'); ?>
    <ul>
        <li><strong>A saved draft keeps the answers, not the files.</strong> Add the files when the form is sent; the form says so under each File upload question.</li>
        <li><strong>Editing a request's answers afterwards</strong> does not change its files.</li>
        <li><strong>A task's form</strong> (a form filled in from a task) does not take files yet.</li>
        <li><strong>Who can open a file:</strong> whoever can see the submissions, and then whoever can see the ticket or task it was copied to.</li>
    </ul>
<?php helpSectionEnd(); ?>

<?php require __DIR__ . '/_bottom.php'; ?>
