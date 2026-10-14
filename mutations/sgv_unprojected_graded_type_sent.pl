# SGV_unprojected_graded_type_sent: A server-graded type without learner_item() has its rows sent whole.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        } else if (static::is_server_graded_type($type)) {
            throw new \coding_exception("Server-graded content type {$type} declares no learner_item()");
        }~;
    $to = q~        }~;
}
s/\Q$from\E/$to/;
