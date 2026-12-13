(function () {
  'use strict';

  const data = window.DOWNLOAD_DATA;
  const byId = function (id) { return document.getElementById(id); };
  const TOP_N = 20;

  function showMessage(text) {
    ['app-section', 'web-section', 'other-section', 'stats'].forEach(function (id) {
      const section = byId(id);
      if (section) {
        section.hidden = true;
      }
    });
    const message = byId('message');
    message.textContent = text;
    message.hidden = false;
  }

  if (!data || !Array.isArray(data.days) || data.days.length === 0) {
    showMessage('No snapshot data yet. The first snapshots are collected by cron; '
      + 'download counts appear once there are at least two snapshots.');
    return;
  }
  if (typeof Chart === 'undefined') {
    showMessage('Chart.js could not be loaded. Make sure assets/chart.umd.min.js is deployed.');
    return;
  }

  const periodSelect = byId('period');
  const viewSelect = byId('view');
  const seriesPicker = byId('series-picker');
  const seriesSelect = byId('series');
  const statsEl = byId('stats');
  const metaEl = byId('meta');
  const notesDetails = byId('notes-details');
  const notesList = byId('notes');
  const notesCount = byId('notes-count');
  let currentGrouping = null;

  const channels = data.channels || {};
  const groups = [
    { id: 'app', files: [] },
    { id: 'web', files: [] },
    { id: 'other', files: [] }
  ];

  groups.forEach(function (group) {
    group.files = data.files.filter(function (file) {
      return (channels[file] || 'other') === group.id;
    });
    group.fileSelect = byId(group.id + '-file');
    group.filePicker = byId(group.id + '-file-picker');
    group.statsEl = byId(group.id + '-stats');
    group.emptyEl = byId(group.id + '-empty');
    group.canvas = byId(group.id + '-chart');
    group.chart = null;

    group.files.forEach(function (name) {
      const option = document.createElement('option');
      option.value = name;
      option.textContent = name;
      group.fileSelect.appendChild(option);
    });
    if (group.id === 'other') {
      byId('other-section').hidden = group.files.length === 0;
    }
    group.fileSelect.addEventListener('change', function () { renderGroup(group, currentGrouping); });
  });

  /** ISO-ish period key for a YYYY-MM-DD day string. */
  function periodKey(day, period) {
    if (period === 'day') {
      return day;
    }
    if (period === 'month') {
      return day.slice(0, 7);
    }
    const parts = day.split('-').map(Number);
    const date = new Date(Date.UTC(parts[0], parts[1] - 1, parts[2]));
    // ISO week: shift to Thursday, then find week 1 of that year.
    const dayNumber = (date.getUTCDay() + 6) % 7;
    const thursday = new Date(date.getTime());
    thursday.setUTCDate(thursday.getUTCDate() - dayNumber + 3);
    const year = thursday.getUTCFullYear();
    const firstThursday = new Date(Date.UTC(year, 0, 4));
    const firstDayNumber = (firstThursday.getUTCDay() + 6) % 7;
    firstThursday.setUTCDate(firstThursday.getUTCDate() - firstDayNumber + 3);
    const week = 1 + Math.round((thursday - firstThursday) / 604800000);
    return year + '-W' + String(week).padStart(2, '0');
  }

  function buildGrouping() {
    const period = periodSelect.value === 'week' || periodSelect.value === 'month'
      ? periodSelect.value
      : 'day';
    const keys = [];
    const daysByKey = new Map();
    data.days.forEach(function (day, index) {
      const key = periodKey(day, period);
      if (!daysByKey.has(key)) {
        daysByKey.set(key, []);
        keys.push(key);
      }
      daysByKey.get(key).push(index);
    });
    return { period: period, keys: keys, daysByKey: daysByKey };
  }

  function aggregate(files, grouping) {
    return files.map(function (file) {
      const values = grouping.keys.map(function (key) {
        const numbers = grouping.daysByKey.get(key)
          .map(function (i) { return data.daily[file][i]; })
          .filter(function (v) { return v !== null && v !== undefined; });
        return numbers.length ? numbers.reduce(function (a, b) { return a + b; }, 0) : null;
      });
      return {
        file: file,
        values: values,
        total: values.reduce(function (sum, v) { return sum + (v || 0); }, 0)
      };
    });
  }

  function color(index, alpha) {
    const hue = (index * 137.508) % 360;
    return 'hsla(' + hue.toFixed(1) + ', 65%, 48%, ' + alpha + ')';
  }

  function totalFor(series, index) {
    const values = series.map(function (s) { return s.values[index]; })
      .filter(function (v) { return v !== null && v !== undefined; });
    return values.length ? values.reduce(function (a, b) { return a + b; }, 0) : null;
  }

  function makeDataset(label, values, index, grey) {
    return {
      label: label,
      data: values,
      backgroundColor: grey ? 'rgba(120, 130, 145, 0.55)' : color(index, 0.75),
      borderColor: grey ? 'rgba(120, 130, 145, 0.9)' : color(index, 1),
      borderWidth: 1
    };
  }

  function legendConfig() {
    return {
      display: viewSelect.value === 'stacked',
      position: 'bottom',
      labels: { boxWidth: 12, boxHeight: 12, font: { size: 11 } },
      // Click a legend entry to isolate that file; click it again to restore all.
      onClick: function (_event, item, legend) {
        const active = legend.chart;
        const index = item.datasetIndex ?? item.index;
        const total = active.data.datasets.length;
        if (total < 2 || index === undefined) {
          return;
        }
        const alreadyIsolated = active.data.datasets.every(function (_, i) {
          return i === index || !active.isDatasetVisible(i);
        });
        active.data.datasets.forEach(function (_, i) {
          active.setDatasetVisibility(i, alreadyIsolated || i === index);
        });
        active.update();
      }
    };
  }

  function updateStats(grouping, series) {
    const perPeriod = grouping.keys.map(function (key, i) {
      return { key: key, value: totalFor(series, i) || 0 };
    });
    const grandTotal = perPeriod.reduce(function (sum, p) { return sum + p.value; }, 0);
    const busiest = perPeriod.reduce(function (best, p) {
      return p.value > best.value ? p : best;
    }, { key: '—', value: -1 });
    statsEl.textContent = grandTotal + ' downloads over ' + grouping.keys.length + ' '
      + grouping.period + '(s) — busiest: ' + busiest.key + ' (' + busiest.value + ')'
      + ' — ' + data.snapshotCount + ' snapshots';
  }

  function renderGroup(group, grouping) {
    const series = aggregate(group.files, grouping);
    const total = series.reduce(function (sum, s) { return sum + s.total; }, 0);
    group.statsEl.textContent = total + ' downloads';
    group.emptyEl.hidden = total > 0;
    group.filePicker.hidden = viewSelect.value !== 'file';

    let datasets;
    if (viewSelect.value === 'total') {
      datasets = [makeDataset('All files', grouping.keys.map(function (_, i) {
        return totalFor(series, i);
      }), 0, false)];
    } else if (viewSelect.value === 'file') {
      const chosen = series.find(function (s) { return s.file === group.fileSelect.value; }) || series[0];
      datasets = chosen ? [makeDataset(chosen.file, chosen.values, 0, false)] : [];
    } else {
      const ranked = series.filter(function (s) { return s.total > 0; })
        .slice().sort(function (a, b) { return b.total - a.total; });
      if (seriesSelect.value === 'top' && ranked.length > TOP_N) {
        const top = ranked.slice(0, TOP_N);
        const rest = ranked.slice(TOP_N);
        datasets = top.map(function (s) {
          return makeDataset(s.file, s.values, data.files.indexOf(s.file), false);
        });
        datasets.push(makeDataset(
          'Other (' + rest.length + ' files)',
          grouping.keys.map(function (_, i) { return totalFor(rest, i); }),
          0, true
        ));
      } else {
        datasets = ranked.map(function (s) {
          return makeDataset(s.file, s.values, data.files.indexOf(s.file), false);
        });
      }
    }

    if (group.chart) {
      group.chart.destroy();
    }
    group.chart = new Chart(group.canvas, {
      type: 'bar',
      data: { labels: grouping.keys, datasets: datasets },
      options: {
        responsive: true,
        maintainAspectRatio: false,
        interaction: { mode: 'index', intersect: false },
        plugins: {
          legend: legendConfig(),
          tooltip: {
            // Only list series that actually contributed a value at this point.
            filter: function (item) {
              return (item.parsed.y ?? 0) !== 0;
            },
            callbacks: {
              label: function (context) {
                return ' ' + context.dataset.label + ': ' + (context.parsed.y ?? 0);
              },
              footer: function (items) {
                const sum = items.reduce(function (s, item) { return s + (item.parsed.y || 0); }, 0);
                return items.length > 1 ? 'Total: ' + sum : '';
              }
            }
          }
        },
        scales: {
          x: {
            stacked: viewSelect.value === 'stacked',
            grid: { display: false },
            ticks: { maxRotation: 50, minRotation: 0, font: { size: 10 } }
          },
          y: {
            stacked: viewSelect.value === 'stacked',
            beginAtZero: true,
            title: { display: true, text: 'Downloads' },
            ticks: { precision: 0 }
          }
        }
      }
    });
  }

  function render() {
    const grouping = buildGrouping();
    currentGrouping = grouping;
    seriesPicker.hidden = viewSelect.value !== 'stacked';
    updateStats(grouping, aggregate(data.files, grouping));
    groups.forEach(function (group) {
      if (group.files.length > 0) {
        renderGroup(group, grouping);
      }
    });
  }

  if (data.range && data.range.from && data.range.to) {
    metaEl.textContent = 'Data: ' + data.range.from + ' → ' + data.range.to
      + ' · transformed ' + data.generatedAt;
  }

  const notes = Array.isArray(data.notes) ? data.notes : [];
  const spikes = notes.filter(function (note) { return note.type === 'spike'; });
  if (spikes.length > 0) {
    const alerts = byId('alerts');
    alerts.textContent = '⚠ ' + spikes.length + ' suspected hotlinking spike(s) — see Data notes below.';
    alerts.hidden = false;
  }
  if (notes.length > 0) {
    notesCount.textContent = String(notes.length);
    notes.forEach(function (note) {
      const item = document.createElement('li');
      item.textContent = (note.type === 'spike' ? '⚠ ' : '')
        + (note.channel ? '[' + note.channel + '] ' : '')
        + note.day + ' · ' + note.file + ' · ' + note.detail;
      notesList.appendChild(item);
    });
    notesDetails.hidden = false;
  }

  periodSelect.addEventListener('change', render);
  viewSelect.addEventListener('change', render);
  seriesSelect.addEventListener('change', render);
  render();
})();
