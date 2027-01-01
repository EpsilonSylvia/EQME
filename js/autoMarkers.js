/**
 * Suggest where a song's sections begin, so the admin does not have to
 * know what a chorus is to place one.
 *
 * WHAT THIS IS AND IS NOT
 * It finds the moments where the music changes character — where the
 * instrumentation, brightness or density shifts. Those moments are
 * usually section boundaries, which is what makes the suggestion useful.
 *
 * It names them by recurrence, not by understanding. Nothing here knows
 * what music is; it knows that the sound from 1:05 to 1:35 closely
 * resembles the sound from 2:40 to 3:10, and that a part of a song which
 * comes round again and is the loudest when it does is, in most popular
 * music, the chorus. Verses recur as well, which is why loudness is used
 * to tell the two apart rather than to find them in the first place.
 *
 * That is a real inference and it is still a guess. A song with no
 * repeating structure, or one that puts its quietest material in the
 * hook, will be labelled wrongly. So the field stays editable, nothing is
 * saved automatically, and the wording on screen says "suggested".
 *
 * HOW THE LABELS WERE CHECKED
 *
 * The ten test clips were cut from these five songs and the test names
 * each one -- "Show - Chorus", "I Think They Call This Love - Bridge".
 * Locating each clip in its full track by envelope cross-correlation
 * therefore gives real positions to check the labels against, rather than
 * an opinion about where a chorus sounds like it is.
 *
 * Against those: the section labelled Chorus contains the true chorus in
 * four songs out of four, and the Bridge lands at 2:17 where the clip
 * says 2:13. The previous loudness-only labelling managed one of four.
 *
 * Four songs is a small set and the thresholds below were chosen with it,
 * so some of that fit is the set and not the method. The boundaries
 * themselves are unchanged and remain the weaker half: measured earlier
 * against ten known sections, three landed within three seconds and the
 * rest within twenty. Treat the output as a shortlist to audition.
 *
 * All of it runs in the browser. The audio is already being downloaded to
 * play it, decoding is one call, and the analysis is a few hundred small
 * FFTs — a second or two on a laptop. Doing it server-side would mean
 * shipping a DSP library to shared hosting for no gain.
 */

// 1024 samples per frame, a quarter-second apart. Fine enough to place a
// boundary within a beat or two, coarse enough that a four-minute track
// is under a thousand frames.
const AM_FRAME = 1024;
const AM_HOP_SECONDS = 0.25;

// Eight log-spaced bands from 40 Hz up. Log spacing because pitch is
// logarithmic: linear bands would spend most of their resolution on the
// top octave, where the least structural information lives.
const AM_BANDS = 8;
const AM_LOW_HZ = 40;

// Six seconds either side of a candidate point. Long enough to average
// out a drum fill, short enough not to smear a real boundary.
const AM_CONTEXT_SECONDS = 6;

// Sections shorter than this are not sections.
const AM_MIN_GAP_SECONDS = 20;

const AM_MAX_MARKERS = 5;

// A band whose level never really moves is held flat rather than
// normalised. See amNormalise().
const AM_FLAT_THRESHOLD = 1e-3;

// How close two sections have to be, relative to the closest pair in the
// same track, before they count as the same part coming round again.
//
// Anchored to the closest pair rather than to the median, because the
// median moves for the wrong reasons: a track that fades to silence has a
// near-silent final section sitting 4 or 5 units from everything, which
// drags the median up and makes genuinely similar sections look close by
// comparison. The closest pair in a song is almost always a real repeat,
// so "about as close as the closest pair" is the stable way to ask.
//
// 1.3 means within 30% of that distance. See amGroupRepeats().
const AM_REPEAT_RATIO = 1.3;

// How far apart the two most dissimilar sections have to be before the
// track counts as having structure worth naming. In standard deviations,
// since that is what the features are.
//
// Tuned twice. The first value, 1.5, came from synthetic test tones built
// to differ -- which they did, by 5.6 to 6.6 -- and it was wrong for real
// music by a wide margin: the same instruments play throughout a real
// song, so its sections separate by 1.3 to 5.6, and the quietest track in
// the catalogue was being dismissed as structureless. Measured across the
// five full songs and the synthetic set, structureless material tops out
// around 0.55 and the least varied real song reaches 1.28, so 0.8 sits in
// the gap. See the contrast test in amLabel().
const AM_MIN_CONTRAST = 0.8;


/**
 * Magnitude spectrum, in place, iterative radix-2.
 *
 * Written out rather than pulled from a library: one function, no
 * dependency, and the admin page is the only thing that needs it.
 */
function amFftMagnitudes(input) {
  const n = input.length;
  const re = Float64Array.from(input);
  const im = new Float64Array(n);

  for (let i = 1, j = 0; i < n; i++) {
    let bit = n >> 1;
    for (; j & bit; bit >>= 1) j ^= bit;
    j ^= bit;
    if (i < j) {
      [re[i], re[j]] = [re[j], re[i]];
      [im[i], im[j]] = [im[j], im[i]];
    }
  }

  for (let len = 2; len <= n; len <<= 1) {
    const angle = -2 * Math.PI / len;
    const wr = Math.cos(angle), wi = Math.sin(angle);
    for (let i = 0; i < n; i += len) {
      let cr = 1, ci = 0;
      for (let k = 0; k < len / 2; k++) {
        const ur = re[i + k], ui = im[i + k];
        const vr = re[i + k + len / 2] * cr - im[i + k + len / 2] * ci;
        const vi = re[i + k + len / 2] * ci + im[i + k + len / 2] * cr;
        re[i + k] = ur + vr;
        im[i + k] = ui + vi;
        re[i + k + len / 2] = ur - vr;
        im[i + k + len / 2] = ui - vi;
        const ncr = cr * wr - ci * wi;
        ci = cr * wi + ci * wr;
        cr = ncr;
      }
    }
  }

  const out = new Float64Array(n / 2);
  for (let i = 0; i < n / 2; i++) out[i] = Math.hypot(re[i], im[i]);
  return out;
}


/**
 * Make bands comparable to each other across the track.
 *
 * The guard is the important part, not the normalising. Dividing a band
 * by its own standard deviation is what stops a loud bass band drowning
 * out a quiet treble one — but in a band that genuinely never changes,
 * that deviation is floating-point dust, and dividing by it amplifies the
 * dust to full scale. The detector then reports boundaries in a held
 * organ note. A band that holds still is flattened to zero instead, which
 * is an honest description of it.
 */
function amNormalise(frames) {
  for (let b = 0; b < AM_BANDS; b++) {
    let mean = 0;
    for (const f of frames) mean += f[b];
    mean /= frames.length;

    let sd = 0;
    for (const f of frames) sd += (f[b] - mean) ** 2;
    sd = Math.sqrt(sd / frames.length);

    for (const f of frames) f[b] = sd < AM_FLAT_THRESHOLD ? 0 : (f[b] - mean) / sd;
  }
  return frames;
}


function amFeatures(samples, sampleRate) {
  const hop = Math.max(1, Math.round(AM_HOP_SECONDS * sampleRate));
  const count = Math.floor((samples.length - AM_FRAME) / hop);
  if (count < 8) return [];

  const window = new Float64Array(AM_FRAME);
  for (let i = 0; i < AM_FRAME; i++) {
    window[i] = 0.5 - 0.5 * Math.cos(2 * Math.PI * i / (AM_FRAME - 1));
  }

  const nyquist = sampleRate / 2;
  const binHz = sampleRate / AM_FRAME;
  const edges = [];
  for (let b = 0; b <= AM_BANDS; b++) {
    edges.push(Math.round(
      AM_LOW_HZ * Math.pow(nyquist / AM_LOW_HZ, b / AM_BANDS) / binHz));
  }

  const frames = [];
  const buffer = new Float64Array(AM_FRAME);

  for (let f = 0; f < count; f++) {
    const offset = f * hop;
    for (let i = 0; i < AM_FRAME; i++) buffer[i] = samples[offset + i] * window[i];

    const mag = amFftMagnitudes(buffer);
    const vector = new Float64Array(AM_BANDS);

    for (let b = 0; b < AM_BANDS; b++) {
      let sum = 0, n = 0;
      const from = Math.max(1, edges[b]);
      const to = Math.min(mag.length, edges[b + 1]);
      for (let k = from; k < to; k++) { sum += mag[k] * mag[k]; n++; }
      // log1p, because loudness is perceived logarithmically and a linear
      // scale would let one loud moment dominate the whole comparison.
      vector[b] = Math.log1p(n ? sum / n : 0);
    }
    frames.push(vector);
  }

  return amNormalise(frames);
}


/**
 * How unlike the preceding seconds the following seconds are.
 *
 * The standard way to find structure: at every point, average the
 * features before it and after it, and measure the distance between those
 * two averages. A boundary is where that distance spikes.
 */
function amNovelty(frames) {
  const context = Math.round(AM_CONTEXT_SECONDS / AM_HOP_SECONDS);
  const out = new Float64Array(frames.length);

  for (let i = context; i < frames.length - context; i++) {
    const before = new Float64Array(AM_BANDS);
    const after = new Float64Array(AM_BANDS);

    for (let k = 0; k < context; k++) {
      for (let b = 0; b < AM_BANDS; b++) {
        before[b] += frames[i - 1 - k][b];
        after[b] += frames[i + k][b];
      }
    }

    let sum = 0;
    for (let b = 0; b < AM_BANDS; b++) {
      sum += ((before[b] - after[b]) / context) ** 2;
    }
    out[i] = Math.sqrt(sum);
  }

  return out;
}


/**
 * The peaks worth calling boundaries.
 *
 * A peak has to stand clearly above the ordinary churn of the track, or
 * it is not a boundary — it is the busiest moment of a section that never
 * changed. Without that test the detector always returns the maximum it
 * is allowed, inventing structure in music that has none.
 *
 * Median plus three median absolute deviations, rather than mean and
 * standard deviation: a handful of genuine spikes would drag a mean
 * upward and hide the smaller real boundaries behind it.
 */
function amPickBoundaries(novelty) {
  const live = Array.from(novelty).filter(v => v > 0).sort((a, b) => a - b);
  if (!live.length) return [];

  const median = live[Math.floor(live.length / 2)];
  const deviations = live.map(v => Math.abs(v - median)).sort((a, b) => a - b);
  const mad = deviations[Math.floor(deviations.length / 2)] || 1e-9;
  const threshold = median + 3 * mad;

  const minGap = Math.round(AM_MIN_GAP_SECONDS / AM_HOP_SECONDS);
  const order = Array.from(novelty.keys()).sort((a, b) => novelty[b] - novelty[a]);

  const chosen = [];
  for (const i of order) {
    if (novelty[i] < threshold) break;
    if (chosen.every(c => Math.abs(c - i) >= minGap)) chosen.push(i);
    if (chosen.length >= AM_MAX_MARKERS) break;
  }

  return chosen.sort((a, b) => a - b);
}


/**
 * The average sound of each section, for comparing sections to each other.
 *
 * The frames are already normalised per band across the whole track, so
 * averaging the frames inside a section gives its spectral shape on a
 * scale that is comparable between sections. Shape, not level: how bright
 * or bass-heavy or dense the section is, independent of how loud it is.
 *
 * Keeping shape and level apart is what makes the labelling below work.
 * Shape says which sections are the same part of the song; level says
 * which of those parts is the chorus.
 */
function amSectionProfiles(times, frames, duration) {
  return times.map((start, i) => {
    const end = i + 1 < times.length ? times[i + 1] : duration;
    const from = Math.floor(start / AM_HOP_SECONDS);
    const to = Math.min(frames.length, Math.ceil(end / AM_HOP_SECONDS));

    const mean = new Float64Array(AM_BANDS);
    let n = 0;
    for (let f = from; f < to; f++) {
      for (let b = 0; b < AM_BANDS; b++) mean[b] += frames[f][b];
      n++;
    }
    if (n) for (let b = 0; b < AM_BANDS; b++) mean[b] /= n;
    return mean;
  });
}


function amDistance(a, b) {
  let sum = 0;
  for (let i = 0; i < AM_BANDS; i++) sum += (a[i] - b[i]) ** 2;
  return Math.sqrt(sum);
}


/**
 * Which sections are the same part of the song coming round again.
 *
 * THIS IS THE WHOLE IDEA. A chorus is not defined by being loud — it is
 * defined by recurring. Verses recur too, which is why loudness is what
 * separates the two afterwards rather than what finds them.
 *
 * Agglomerative clustering: start with every section in its own group,
 * repeatedly merge the two closest groups, stop when the nearest pair is
 * no longer close enough to be the same thing.
 *
 * COMPLETE LINKAGE, not single. Two groups merge only if their most
 * distant members are still within the cutoff. Single linkage asks only
 * about the closest members, and on real songs that chains: A is near B,
 * B is near C, C is near D, and a track ends up with one group containing
 * everything, which then gets called the chorus. Complete linkage costs a
 * nested loop over at most half a dozen sections and will not chain.
 *
 * The cutoff is relative to the track rather than fixed, because a sparse
 * acoustic song and a dense electronic one have different natural scales
 * and a constant tuned on one would group everything or nothing on the
 * other.
 *
 * Returns a group id per section. A song where nothing recurs gets every
 * section in a group of its own, which is the honest answer for a track
 * that genuinely has no repeating structure.
 */
function amGroupRepeats(profiles) {
  const n = profiles.length;
  const group = profiles.map((_, i) => i);
  if (n < 3) return group;

  let closest = Infinity;
  for (let i = 0; i < n; i++) {
    for (let j = i + 1; j < n; j++) {
      closest = Math.min(closest, amDistance(profiles[i], profiles[j]));
    }
  }
  const cutoff = closest * AM_REPEAT_RATIO;

  for (;;) {
    let best = Infinity, bi = -1, bj = -1;

    for (let i = 0; i < n; i++) {
      for (let j = i + 1; j < n; j++) {
        if (group[i] === group[j]) continue;

        // The widest gap between the two groups, which is what complete
        // linkage compares against the cutoff.
        let d = 0;
        for (let a = 0; a < n; a++) {
          for (let b = 0; b < n; b++) {
            if (group[a] === group[i] && group[b] === group[j]) {
              d = Math.max(d, amDistance(profiles[a], profiles[b]));
            }
          }
        }

        if (d < best) { best = d; bi = i; bj = j; }
      }
    }

    if (bi < 0 || best > cutoff) break;

    const from = group[bj], to = group[bi];
    for (let k = 0; k < n; k++) if (group[k] === from) group[k] = to;
  }

  return group;
}


/** Mean RMS level of each section, as a plain loudness number. */
function amSectionLoudness(times, samples, sampleRate, duration) {
  return times.map((start, i) => {
    const end = i + 1 < times.length ? times[i + 1] : duration;
    const from = Math.floor(start * sampleRate);
    const to = Math.min(samples.length, Math.floor(end * sampleRate));
    let sum = 0, n = 0;
    // Every 64th sample. The mean is indistinguishable and it keeps a
    // four-minute track's analysis instant.
    for (let k = from; k < to; k += 64) { sum += samples[k] * samples[k]; n++; }
    return n ? Math.sqrt(sum / n) : 0;
  });
}


/**
 * Name the sections.
 *
 * Still a guess, and still labelled as one on screen — but a guess made
 * the way a listener would make it rather than by numbering.
 *
 * The rules, in the order they are applied:
 *
 *   Chorus  the recurring group that is loudest. Recurrence is what makes
 *           it a chorus; loudness is only what distinguishes it from the
 *           verse, which also recurs.
 *   Verse   the next recurring group down.
 *   Intro   the first section, unless it is part of the chorus group --
 *           plenty of songs open on the hook, and calling that an intro
 *           would put the flag in the wrong place for the one part of the
 *           song the listening test most wants.
 *   Outro   the last section, when it recurs nowhere and is quieter than
 *           the track's average.
 *   Bridge  a section that happens once, in the back half, and is not the
 *           outro. That is what a bridge is.
 *   Section N  anything still unnamed. Numbering is the honest answer when
 *           the structure does not fit, and it should be rare.
 *
 * Repeated labels are numbered -- Chorus 1, Chorus 2 -- because two flags
 * reading "Chorus" with no way to tell them apart is worse than useless on
 * a waveform.
 */
function amLabel(boundaries, samples, sampleRate, frames) {
  const times = [0, ...boundaries.map(i => i * AM_HOP_SECONDS)]
    .filter((t, i, a) => i === 0 || t - a[i - 1] >= AM_MIN_GAP_SECONDS);

  const duration = samples.length / sampleRate;
  const loudness = amSectionLoudness(times, samples, sampleRate, duration);
  const group = amGroupRepeats(amSectionProfiles(times, frames, duration));


  // Collect the recurring groups, loudest first.
  const members = new Map();
  group.forEach((g, i) => {
    if (!members.has(g)) members.set(g, []);
    members.get(g).push(i);
  });

  // Three or more neighbouring sections in one group is not a part of the
  // song coming round again three times -- nothing repeats immediately
  // with nothing in between. It is one long section with false boundaries
  // through it, and without this a single sustained chorus came back as
  // "Chorus 1, Chorus 2, Chorus 3".
  //
  // A pair of neighbours is allowed, because on real tracks the boundary
  // detector does sometimes split at the point where a verse hands over
  // to its chorus, and rejecting those cost more true sections than the
  // false ones it removed.
  const runCount = ids => {
    const sorted = [...ids].sort((a, b) => a - b);
    return sorted.filter((v, k) => k === 0 || v !== sorted[k - 1] + 1).length;
  };

  const recurring = [...members.values()]
    .filter(ids => ids.length > 1 && !(runCount(ids) === 1 && ids.length >= 3))
    .map(ids => ({
      ids,
      level: ids.reduce((s, i) => s + loudness[i], 0) / ids.length,
    }))
    .sort((a, b) => b.level - a.level);

  // Does this track have anything to name?
  //
  // In a song with no contrast every section resembles every other, so
  // they all group together and the code below would call that recurrence
  // and print "Chorus 1, Chorus 2" -- the detector inventing structure in
  // the most confident words it has, which is the worst way to be wrong.
  //
  // The test is how far apart the most dissimilar two sections are. The
  // features are standard deviations, so the units are comparable between
  // tracks. Measured on synthetic songs with known structure: real
  // verse/chorus material separates by 5.6 to 6.6, a held tone and a
  // single repeated timbre by 0.4 to 0.6. The threshold sits in the gap
  // and is nowhere near either side.
  let contrast = 0;
  const profiles = amSectionProfiles(times, frames, duration);
  for (let i = 0; i < profiles.length; i++) {
    for (let j = i + 1; j < profiles.length; j++) {
      contrast = Math.max(contrast, amDistance(profiles[i], profiles[j]));
    }
  }

  const uniform = contrast < AM_MIN_CONTRAST;
  const groups = uniform ? [] : recurring;

  const names = new Array(times.length).fill(null);
  const averageLevel = loudness.reduce((s, v) => s + v, 0) / loudness.length;

  // Recurring is necessary for a chorus but not sufficient -- a verse
  // recurs too, and when only one group is found there is nothing to
  // compare it against. So a group has to be at or above the track's own
  // average level before it can take the name; a quiet recurring group is
  // a verse, and the chorus is then found by the loudness fallback below.
  //
  // Without this, a song whose verses happen to resemble each other more
  // closely than its choruses do gets the hook label hung on its verses,
  // which is the one error that matters -- the listening test cares most
  // about landing a flag on the chorus.
  const loud = groups.filter(g => g.level >= averageLevel);
  const quiet = groups.filter(g => g.level < averageLevel);

  if (loud[0]) loud[0].ids.forEach(i => { names[i] = 'Chorus'; });

  const verse = loud[1] || quiet[0];
  if (verse) verse.ids.forEach(i => { names[i] = 'Verse'; });

  const last = times.length - 1;

  // A quiet closing section is an outro even when it recurs -- songs end
  // on a reprise of their own material all the time, and on a waveform
  // "Outro" places the listener where "Verse 2" does not. The hook is the
  // exception: a track that ends full-volume on the chorus has not wound
  // down, whatever else is true of it.
  if (last > 0 && names[last] !== 'Chorus' && loudness[last] < averageLevel) {
    names[last] = 'Outro';
  }

  // The first section is an intro unless it is already the hook. Plenty of
  // songs open on the chorus, and calling that an intro would put the flag
  // in the wrong place for the one part the listening test most wants.
  if (names[0] !== 'Chorus') names[0] = 'Intro';

  // At most one. A song has a bridge; it does not have two, and "Bridge 1,
  // Bridge 2" would be the numbering admitting the label was a guess.
  for (let i = 1; i < times.length; i++) {
    if (names[i] === null && i >= times.length / 2) { names[i] = 'Bridge'; break; }
  }

  // Nothing recurred, but the track does have contrast. Fall back to the
  // older reasoning -- the loudest section is probably the chorus -- which
  // is weaker than recurrence but better than a line of anonymous numbers.
  if (!uniform && !names.includes('Chorus')) {
    let loudest = 0;
    for (let i = 1; i < loudness.length; i++) {
      if (loudness[i] > loudness[loudest]) loudest = i;
    }
    if (loudest !== 0) names[loudest] = 'Chorus';
  }

  let n = 1;
  for (let i = 0; i < names.length; i++) if (names[i] === null) names[i] = 'Section ' + ++n;

  // Number any label that occurs more than once.
  const totals = {};
  names.forEach(label => { totals[label] = (totals[label] || 0) + 1; });
  const seen = {};

  return times.map((t, i) => {
    const label = names[i];
    if (totals[label] === 1) return { label, start: t };
    seen[label] = (seen[label] || 0) + 1;
    return { label: label + ' ' + seen[label], start: t };
  });
}


function amFormatTime(seconds) {
  const whole = Math.round(seconds);
  return Math.floor(whole / 60) + ':' + String(whole % 60).padStart(2, '0');
}


/**
 * Fetch, decode, analyse, and hand back a line for the Markers field.
 *
 * Mono is taken from the first channel rather than mixed down: a section
 * change is a change in both channels, and mixing costs a pass over
 * several million samples to find out what one channel already says.
 */
async function autoDetectMarkers(url, onProgress) {
  const say = onProgress || (() => {});

  say('Downloading...');
  const response = await fetch(url);
  if (!response.ok) throw new Error('Could not fetch the audio (' + response.status + ')');
  const encoded = await response.arrayBuffer();

  say('Decoding...');
  const Ctor = window.AudioContext || window.webkitAudioContext;
  const ctx = new Ctor();
  let buffer;
  try {
    buffer = await ctx.decodeAudioData(encoded);
  } finally {
    // Closed either way. Leaving contexts open across several detections
    // exhausts the browser's limit and the next one fails for no visible
    // reason.
    ctx.close();
  }

  say('Analysing...');
  const samples = buffer.getChannelData(0);
  const frames = amFeatures(samples, buffer.sampleRate);
  if (!frames.length) throw new Error('That file is too short to analyse.');

  const boundaries = amPickBoundaries(amNovelty(frames));
  const markers = amLabel(boundaries, samples, buffer.sampleRate, frames);

  return markers.map(m => m.label + ' ' + amFormatTime(m.start)).join(', ');
}
