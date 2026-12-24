# IA03_UNLOADED_TYPE_KEPT: The interactions of a type that did not load stay in the player.
BEGIN {
    $from = q~                    dropUnloadedInteractions(releventAnnotations);
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
