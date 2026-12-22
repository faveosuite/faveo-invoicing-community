const listCrumb = { title: 'All organisations', titleKey: 'organizations.all_organizations', to: '/organizations' }

export default [
    { path: '/organizations',             component: () => import('../../pages/admin/organizations/OrganizationIndex.vue'),       meta: { title: 'Organisations', titleKey: 'organizations.all_organizations' } },
    { path: '/organizations/create',      component: () => import('../../pages/admin/organizations/OrganizationCreateEdit.vue'),  meta: { title: 'Create organisation', titleKey: 'organizations.create', breadcrumb: [listCrumb, { title: 'Create organisation', titleKey: 'organizations.create' }] } },
    { path: '/organizations/suggestions', component: () => import('../../pages/admin/organizations/OrganizationSuggestions.vue'), meta: { title: 'Suggestions', titleKey: 'organizations.suggestions', breadcrumb: [listCrumb, { title: 'Suggestions', titleKey: 'organizations.suggestions' }] } },
    { path: '/organizations/:id(\\d+)',      component: () => import('../../pages/admin/organizations/OrganizationShow.vue'),        meta: { title: 'Organisation details', titleKey: 'organizations.details', breadcrumb: [listCrumb, { title: 'Organisation details', titleKey: 'organizations.details' }] } },
    { path: '/organizations/:id(\\d+)/edit', component: () => import('../../pages/admin/organizations/OrganizationCreateEdit.vue'),  meta: { title: 'Edit organisation', titleKey: 'organizations.edit', breadcrumb: [listCrumb, { title: 'Edit organisation', titleKey: 'organizations.edit' }] } },
]
