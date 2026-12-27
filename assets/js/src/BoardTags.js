/* global customElements, HTMLElement */
;(function () {
  if (customElements.get('xe-board-tags')) return
  let sequence = 0

  class BoardTags extends HTMLElement {
    connectedCallback () {
      if (this.input) {
        this.form = this.input.form
        this.form?.addEventListener('reset', this.resetTags)
        return
      }
      if (!this.querySelector('input')) {
        document.addEventListener('DOMContentLoaded', () => {
          if (this.isConnected) this.connectedCallback()
        }, { once: true })
        return
      }
      const input = this.input = this.querySelector('input')
      const list = this.list = document.createElement('datalist')
      list.id = `xe-board-suggestions-${++sequence}`
      input.setAttribute('list', list.id)
      this.append(list)
      this.tags = new Map()
      const initial = JSON.parse(this.dataset.tags)
      this.resetTags = () => {
        this.clearSearch()
        for (const tag of this.tags.keys()) this.removeTag(tag)
        initial.forEach(tag => this.addTag(tag))
      }
      this.resetTags()
      this.form = input.form
      this.form?.addEventListener('reset', this.resetTags)
      input.addEventListener('keydown', event => {
        if (event.isComposing || event.keyCode === 229) return
        if (event.key === 'Enter' || event.key === ',') {
          event.preventDefault()
          this.commit()
        } else if (event.key === 'Backspace' && !input.value && this.tags.size) {
          this.removeTag(Array.from(this.tags.keys()).pop())
        }
      })
      input.addEventListener('input', event => {
        if (event.isComposing) return
        const parts = input.value.split(',')
        input.value = parts.pop()
        parts.forEach(tag => this.addTag(tag))
        this.clearSearch()
        const keyword = input.value.trim()
        if (!keyword) return
        this.timer = setTimeout(() => {
          const xe = window.XE
          this.request = xe.ajax({
            url: xe.config.getters['router/origin'] + this.dataset.url,
            type: 'get',
            dataType: 'json',
            useXeToast: false,
            error: (xhr, status) => {
              if (status !== 'abort') xe.toastByStatus(xhr.status, '태그 검색에 실패했습니다.')
            },
            data: { string: keyword, instance_id: input.form?.dataset.instance_id },
            success: items => {
              if (input.value.trim() !== keyword) return
              list.replaceChildren()
              for (const { word } of items) {
                if (!this.tags.has(word)) list.append(new window.Option(word, word))
              }
            }
          })
        }, 500)
      })
      input.addEventListener('change', () => this.commit())
      input.addEventListener('compositionend', () => input.dispatchEvent(new Event('input')))
    }

    disconnectedCallback () {
      this.form?.removeEventListener('reset', this.resetTags)
      this.clearSearch()
    }

    clearSearch () {
      clearTimeout(this.timer)
      this.request?.abort()
      this.request = null
      this.list?.replaceChildren()
    }

    commit () {
      this.addTag(this.input.value)
      this.input.value = ''
      this.clearSearch()
    }

    addTag (text) {
      const tag = text.trim()
      if (!tag || this.tags.has(tag)) return
      const button = document.createElement('button')
      button.type = 'button'
      button.textContent = `${tag} ×`
      button.addEventListener('click', () => {
        this.removeTag(tag)
        this.input.focus()
      })
      const hidden = document.createElement('input')
      hidden.type = 'hidden'
      hidden.name = '_tags[]'
      hidden.className = 'paramTags'
      hidden.value = tag
      this.tags.set(tag, [button, hidden])
      this.input.before(button, hidden)
    }

    removeTag (tag) {
      this.tags.get(tag).forEach(element => element.remove())
      this.tags.delete(tag)
    }
  }

  customElements.define('xe-board-tags', BoardTags)
})()
