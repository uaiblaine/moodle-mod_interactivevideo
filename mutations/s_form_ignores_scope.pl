# S_form_ignores_scope: The interaction form saves whatever content id was posted.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        } else if (!main::can_use_content((int) $data['contentid'], $this->authoritative_fields()['courseid'])) {~;
    $to = q~        } else if (false) {~;
}
s/\Q$from\E/$to/;
