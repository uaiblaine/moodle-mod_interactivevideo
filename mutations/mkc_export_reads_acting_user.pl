# MKC_export_reads_acting_user: The export takes its subject from $USER, not from the contextlist.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        $user = $contextlist->get_user();
~;
    $to = q~        global $USER;
        $user = $USER;
~;
}
s/\Q$from\E/$to/;
