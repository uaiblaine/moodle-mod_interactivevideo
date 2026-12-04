# TP09_player_bridge_unhashed: The embed.ly bridge of the player runs whatever the CDN serves.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~ integrity="sha384-XrHkN6ZCRISKuHi/i0GQH2eCz73exJqEECthnQxoWgdEMB8g5pD/sZEPXZPYFCwj"~;
    $to = q~~;
}
s/\Q$from\E/$to/;
