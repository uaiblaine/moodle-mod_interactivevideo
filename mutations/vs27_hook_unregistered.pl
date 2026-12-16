# VS27_hook_unregistered: the footer callback is not registered.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~::video_sources_for_page'~;
    $to = q~::launch_player_modal'~;
}
s/\Q$from\E/$to/;
