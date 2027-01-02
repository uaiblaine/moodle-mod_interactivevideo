# SGY_own_clear_graded_unchecked: a learner's own clear of an interaction no longer refuses a server-graded type.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~            throw new \moodle_exception('nopermission', 'mod_interactivevideo');
        }
        static::require_client_writable_type((string) $item->type);
        return $item;~;
    $to = q~            throw new \moodle_exception('nopermission', 'mod_interactivevideo');
        }
        return $item;~;
}
s/\Q$from\E/$to/;
