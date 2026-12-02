const categoryLimits = { pizza: 10, drink: 20, snack: 30, dessert: 30 }
const totalLimit = 30
const categoryOf = product => product?.category?.trim().toLowerCase()

export const limitMessage = 'Достигнут лимит количества в корзине.'

export function remainingQuantity(items, product) {
  const category = categoryOf(product)
  if (!Object.hasOwn(categoryLimits, category)) return 0

  let total = 0
  const categoryTotals = new Map()
  for (const item of items ?? []) {
    total += item.quantity
    const itemCategory = categoryOf(item.product)
    if (!Object.hasOwn(categoryLimits, itemCategory)) return 0
    const categoryTotal = (categoryTotals.get(itemCategory) ?? 0) + item.quantity
    if (categoryTotal > categoryLimits[itemCategory]) return 0
    categoryTotals.set(itemCategory, categoryTotal)
  }

  return Math.max(0, Math.min(totalLimit - total, categoryLimits[category] - (categoryTotals.get(category) ?? 0)))
}

export function visibleCart(items, pending, paused) {
  return items?.flatMap(item => {
    const change = paused?.has(String(item.id)) ? null : pending?.[item.id]
    if (change?.remove) return []
    return [{ ...item, quantity: change?.quantity ?? item.quantity }]
  })
}

export function cartExceedsLimits(items) {
  const accepted = []
  for (const item of items ?? []) {
    if (!Number.isSafeInteger(item.quantity) || item.quantity < 1 || item.quantity > remainingQuantity(accepted, item.product)) return true
    accepted.push(item)
  }
  return false
}
