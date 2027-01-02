# RTP1_zero_not_asked: going back to zero is ignored, so a replay stays at the end.
s/if \(!Number\.isFinite\(time\)\)/if (!time)/;
