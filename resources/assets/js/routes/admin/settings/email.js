export default [
    { path: '/settings/email/settings',              component: () => import('../../../pages/admin/settings/email/EmailSettings.vue'),    meta: { title: 'Email Settings',    titleKey: 'message.email_settings' } },
    { path: '/settings/email/layout',                component: () => import('../../../pages/admin/settings/email/EmailLayout.vue'),      meta: { title: 'Email Layout',      titleKey: 'message.email_layout' } },
    { path: '/settings/email/alerts',                component: () => import('../../../pages/admin/settings/email/Alerts.vue'),           meta: { title: 'Notification Alerts', titleKey: 'message.notification_alerts' } },
    { path: '/settings/email/templates',             component: () => import('../../../pages/admin/settings/email/Templates.vue'),        meta: { title: 'Template Sets',     titleKey: 'message.template_sets' } },
    { path: '/settings/email/template-sets/:setId/templates',          component: () => import('../../../pages/admin/settings/email/TemplateList.vue'), meta: { title: 'Email Templates', titleKey: 'message.email_templates' } },
    { path: '/settings/email/template-sets/:setId/templates/:id/edit', component: () => import('../../../pages/admin/settings/email/TemplateEdit.vue'), meta: { title: 'Edit Template',   titleKey: 'message.edit_template' } },
]
