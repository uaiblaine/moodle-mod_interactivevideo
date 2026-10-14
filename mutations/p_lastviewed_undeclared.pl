# P_lastviewed_undeclared: Drop the declaration of the learner's last playback position.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~            "lastviewed" => "privacy:metadata:lastviewed",
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
