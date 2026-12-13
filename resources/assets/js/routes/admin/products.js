import http from '@/plugins/axios'

// A plan is one billing option of its product's pricing: send the old plan page there.
async function planToPricing(to) {
    try {
        const res = await http.get(`/pricing/plan/${to.params.id}`)
        return `/products/${res.data.data.product_id}/pricing`
    } catch {
        return '/products/plans'
    }
}

export default [
    { path: '/products',                    component: () => import('../../pages/admin/products/ProductIndex.vue'),               meta: { title: 'All Products', titleKey: 'message.all-products' } },
    { path: '/products/create',             component: () => import('../../pages/admin/products/ProductCreate.vue'),              meta: { title: 'Create New Product', titleKey: 'message.create_new_product' } },
    { path: '/products/apply-build',        component: () => import('../../pages/admin/products/ProductBuildApply.vue'),          meta: { title: 'Shared Build Release', titleKey: 'message.apply_build_to_products' } },
    { path: '/products/:id/edit',           component: () => import('../../pages/admin/products/ProductEdit.vue'),                meta: { title: 'Edit Product', titleKey: 'message.edit_product' } },
    { path: '/products/:id/versions/create', component: () => import('../../pages/admin/products/ProductVersionCreate.vue'),      meta: { title: 'Add Version', titleKey: 'message.add_version' } },
    { path: '/products/:id/versions/:versionId/edit', component: () => import('../../pages/admin/products/ProductVersionEdit.vue'), meta: { title: 'Edit Version', titleKey: 'message.edit_version' } },
    { path: '/products/plans',              component: () => import('../../pages/admin/products/plans/PlanIndex.vue'),         meta: { title: 'All Plans',    titleKey: 'message.all_plans' } },
    // Old plan links (orders, activity log) open the plan's product pricing
    { path: '/products/plans/:id/edit',     component: { render: () => null }, beforeEnter: planToPricing },
    { path: '/products/:id/pricing',        component: () => import('../../pages/admin/products/pricing/ProductPricing.vue'),  meta: { title: 'Pricing',      titleKey: 'message.pricing_edit' } },
    { path: '/products/groups/:id/pricing', component: () => import('../../pages/admin/products/pricing/GroupPricing.vue'),    meta: { title: 'Compare Pricing', titleKey: 'message.pricing_compare' } },
    { path: '/products/features',           component: () => import('../../pages/admin/products/features/FeatureIndex.vue'),   meta: { title: 'Features',     titleKey: 'message.features' } },
    { path: '/products/coupons',            component: () => import('../../pages/admin/products/coupons/CouponIndex.vue'),       meta: { title: 'All Coupons',  titleKey: 'message.all_coupons' } },
    { path: '/products/coupons/create',     component: () => import('../../pages/admin/products/coupons/CouponCreate.vue'),     meta: { title: 'Create New Coupon', titleKey: 'message.create_new_coupon' } },
    { path: '/products/coupons/:id/edit',   component: () => import('../../pages/admin/products/coupons/CouponEdit.vue'),       meta: { title: 'Edit Coupon',  titleKey: 'message.edit_coupon' } },
    { path: '/products/groups',             component: () => import('../../pages/admin/products/groups/ProductGroupIndex.vue'),        meta: { title: 'Product Groups',   titleKey: 'message.product_groups' } },
    { path: '/products/groups/create',      component: () => import('../../pages/admin/products/groups/ProductGroupCreate.vue'),      meta: { title: 'Create Group', titleKey: 'message.create_group' } },
    { path: '/products/groups/:id/edit',    component: () => import('../../pages/admin/products/groups/ProductGroupEdit.vue'),        meta: { title: 'Edit Group',   titleKey: 'message.edit_group' } },
]
