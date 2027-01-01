# SP_view_editor_capability_only: view.php takes an editor by the capability alone.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~$isstaffeditor = \\mod_interactivevideo\\local\\coursestaff::is_staff($modulecontext, 'mod/interactivevideo:edit');~;
    $to = q~$isstaffeditor = has_capability('mod/interactivevideo:edit', $modulecontext);~;
}
s/\Q$from\E/$to/;
