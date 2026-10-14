# RB_repair_failure_aborts: A failing repair aborts the run again.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~                            $summary
                        );
                    } catch (\Throwable $e) {
                        self::note_failure($summary, $sweep->report, $cmid, $userid, $e, false);
                        continue;
                    }~;
    $to = q~                            $summary
                        );
                    } catch (\Throwable $e) {
                        throw $e;
                    }~;
}
s/\Q$from\E/$to/;
