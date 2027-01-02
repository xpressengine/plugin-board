const { test } = require('node:test')
const assert = require('node:assert/strict')
const { readFileSync } = require('node:fs')
const { JSDOM } = require('jsdom')

function page (t, html) {
  const { window } = new JSDOM(html, { url: 'https://example.test/', runScripts: 'outside-only' })
  t.after(() => window.close())
  return window
}

const script = name => readFileSync(`${__dirname}/../assets/js/${name}.js`, 'utf8')

test('preserves quoted tags, deduplicates and submits only each form’s own values', t => {
  const w = page(t, '<form><xe-board-tags><input></xe-board-tags></form>'.repeat(2))
  const [a, b] = w.document.querySelectorAll('xe-board-tags')
  const quoted = '"<img src=x>한글'
  a.dataset.tags = JSON.stringify([quoted])
  b.dataset.tags = '[]'
  w.eval(script('BoardTags'))
  const submitted = field => [...new w.FormData(field.closest('form')).getAll('_tags[]')]
  a.input.value = '한글'
  a.input.dispatchEvent(new w.KeyboardEvent('keydown', { key: 'Enter', isComposing: true }))
  assert.deepEqual(submitted(a), [quoted])
  for (const key of ['Enter', ',']) {
    a.input.value = '한글'
    a.input.dispatchEvent(new w.KeyboardEvent('keydown', { key }))
  }
  assert.deepEqual(submitted(a), [quoted, '한글'])
  assert.deepEqual(submitted(b), [])
  assert.equal(a.querySelector('img'), null)
  a.querySelector('button').click()
  assert.deepEqual(submitted(a), ['한글'])
  a.closest('form').reset()
  assert.deepEqual(submitted(a), [quoted])
})

test('suggestions exclude duplicates and ignore stale responses', t => {
  const w = page(t, '<form data-instance_id="news"><xe-board-tags data-tags=\'["first"]\' data-url="/editor/hashTag"><input></xe-board-tags></form>')
  const calls = []
  w.XE = { config: { getters: { 'router/origin': w.location.origin } }, ajax (options) { calls.push(options); return { abort () {} } } }
  w.setTimeout = callback => callback()
  w.eval(script('BoardTags'))
  const field = w.document.querySelector('xe-board-tags')
  for (const keyword of ['fi', 'fin']) {
    field.input.value = keyword
    field.input.dispatchEvent(new w.Event('input'))
  }
  assert.equal(calls[1].url, 'https://example.test/editor/hashTag')
  assert.equal(calls[1].data.string, 'fin')
  assert.equal(calls[1].data.instance_id, 'news')
  const errors = []
  w.XE.toastByStatus = status => errors.push(status)
  assert.equal(calls[0].useXeToast, false)
  calls[0].error({ status: 0 }, 'abort')
  calls[1].error({ status: 503 }, 'error')
  assert.deepEqual(errors, [503])
  calls[1].success([{ word: 'first' }, { word: 'final' }])
  calls[0].success([{ word: 'stale' }])
  assert.deepEqual([...field.list.options].map(o => o.value), ['final'])
})

test('admin filters restore each dropdown without clicks and submit only changed selections', async t => {
  const dropdown = (name, value, options) => `
    <div class="search_dropdown">
      <input type="hidden" name="${name}" value="${value}">
      <ul>${options.map(v => `<li><a href="#" value="${v}">${v}</a></li>`).join('')}</ul>
    </div>`
  const form = (board, state) => `<form>
    ${dropdown('search_board', board, ['', 'news'])}
    ${dropdown('search_state', state, ['', 'display|20', 'display|10', 'approved|10'])}
  </form>`
  const w = page(t, form('news', 'display|10') + form('', 'approved|10') + form('', 'unknown'))
  w.$ = w.jQuery = require('jquery')(w)
  const [first, second, third] = w.document.forms
  const submitted = []
  let clicks = 0
  w.jQuery('a').on('click', () => { clicks++ })
  w.jQuery('form').on('submit', function (event) {
    event.preventDefault()
    submitted.push([this, ...new w.FormData(this).values()])
  })
  w.eval(script('managerSkin'))
  await new Promise(resolve => w.jQuery(() => resolve()))
  const active = form => [...form.querySelectorAll('li.active a')].map(a => a.getAttribute('value'))
  assert.equal(clicks, 0)
  assert.deepEqual(submitted, [])
  assert.deepEqual(active(first), ['news', 'display|10'])
  assert.deepEqual(active(second), ['', 'approved|10'])
  assert.deepEqual(active(third), [''])
  assert.equal(third.elements.search_state.value, 'unknown')

  first.querySelector('a[value="display|10"]').click()
  assert.deepEqual(submitted, [])
  first.querySelector('a[value="display|20"]').click()
  second.querySelector('a[value="news"]').click()
  assert.deepEqual(submitted, [[first, 'news', 'display|20'], [second, 'news', 'approved|10']])
  assert.deepEqual(active(first), ['news', 'display|20'])
  assert.deepEqual(active(second), ['news', 'approved|10'])
})

test('local period filters clamp month ends and leap years without XE.moment', async t => {
  const w = page(t, '<div class="__xe-period"><div class="__xe-dropdown-form"><input></div><input name="start_created_at"><input name="end_created_at"></div>')
  w.$ = w.jQuery = require('jquery')(w)
  w.XE = {}
  const NativeDate = w.Date
  let now = new NativeDate(2024, 2, 31, 0, 5)
  w.Date = class extends NativeDate {
    constructor (...args) { super(...(args.length ? args : [now])) }
  }
  w.eval(script('board'))
  await new Promise(resolve => w.jQuery(() => resolve()))
  const [input, start, end] = w.document.querySelectorAll('input')
  for (const [period, date] of Object.entries({ '1week': '2024-03-24', '2week': '2024-03-17', '1month': '2024-02-29', '3month': '2023-12-31', '6month': '2023-09-30', all: '' })) {
    w.jQuery(input).val(period).trigger('change')
    assert.equal(start.value, date)
    assert.equal(end.value, '2024-03-31')
  }
  now = new NativeDate(2024, 1, 29)
  input.value = '1year'
  input.dispatchEvent(new w.Event('change'))
  assert.equal(start.value, '2023-02-28')
})
