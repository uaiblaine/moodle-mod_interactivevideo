# K22S_import_can_access: the import source asks can_access_course() again.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        \\mod_interactivevideo\\local\\coursestaff::require_staff($sourcecontext, 'mod/interactivevideo:edit');
~;
    $to = q~        if (!can_access_course(get_course($sourcecm->course), null, '', true)) {
            throw new \\require_login_exception('Course is not available to this user');
        }
        require_capability('mod/interactivevideo:edit', $sourcecontext);
~;
}
s/\Q$from\E/$to/;
