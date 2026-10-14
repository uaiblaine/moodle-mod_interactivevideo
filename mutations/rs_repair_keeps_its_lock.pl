# RS_repair_keeps_its_lock: The repair never releases its lock, so the completion work runs under it.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~                $lock->release();
            }
        }
    }
}~;
    $to = q~                $lock = $lock;
            }
        }
    }
}~;
}
s/\Q$from\E/$to/;
