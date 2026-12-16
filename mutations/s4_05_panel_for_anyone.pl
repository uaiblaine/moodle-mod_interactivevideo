# S405_panel_for_anyone.
BEGIN {
    $from = q~if (!$context || !coursestaff::is_staff($context, 'mod/interactivevideo:addinstance')) {~;
    $to = q~if (!$context) {~;
}
s/\Q$from\E/$to/;
