# PJA_editor_payload_without_view: print the editor's payloads to a user the ajax actions refuse.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        if (!has_capability('mod/interactivevideo:view', $context)) {
            return null;
        }
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
