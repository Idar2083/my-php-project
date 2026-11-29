import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import ProductPhoto from '../src/components/ProductPhoto.vue'

describe('ProductPhoto', () => {
  it('renders the image URL supplied by the API', () => {
    const wrapper = mount(ProductPhoto, {
      props: { product: { id: 7, name: 'Пицца', image_url: '/api/products/7/image' } },
    })

    expect(wrapper.get('img').attributes('src')).toBe('/api/products/7/image')
    expect(wrapper.get('img').attributes('alt')).toContain('Пицца')
  })

  it('shows a placeholder when the image is missing or fails to load', async () => {
    const wrapper = mount(ProductPhoto, {
      props: { product: { id: 7, name: 'Пицца', image_url: null } },
    })

    expect(wrapper.get('.product-photo-missing').text()).toContain('Фото товара не добавлено')
    await wrapper.setProps({ product: { id: 7, name: 'Пицца', image_url: '/api/products/7/image' } })
    await wrapper.get('img').trigger('error')
    expect(wrapper.get('.product-photo-missing').text()).toContain('Не удалось загрузить фотографию')
  })
})
