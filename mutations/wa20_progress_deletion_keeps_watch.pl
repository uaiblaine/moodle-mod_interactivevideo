BEGIN {
    $from = q~                    \mod_interactivevideo\local\watch\recorder::delete_for_users([(int) $rec->userid], [(int) $cm->id]);~;
    $to = q~                    unset($cm);~;
}
s/\Q$from\E/$to/;
