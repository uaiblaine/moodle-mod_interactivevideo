# PJB_editor_payload_unescaped: encode the editor's payloads without the HEX flags.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~return json_encode($value, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);~;
    $to = q~return json_encode($value);~;
}
s/\Q$from\E/$to/;
