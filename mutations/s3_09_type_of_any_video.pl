# S309_type_of_any_video.
BEGIN {
    $from = q~if (!in_array($type, $types, true) && registry::claims($source, (string) $current->videourl)) {~;
    $to = q~if (!in_array($type, $types, true)) {~;
}
s/\Q$from\E/$to/;
