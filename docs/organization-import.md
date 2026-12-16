# 学校组织数据导入

## 仅同步部门

系统管理员在“系统管理 → 组织同步”点击“立即同步部门”，或运行 `php artisan school:sync-departments`。首次部署先执行数据库迁移。系统按中间库 `t_cx_xyxx.dwbm` 新增部门或更新名称，保留原 ID、上级关系和启用状态。来源中缺失的部门继续保留。新增部门的负责人及审批配置需单独维护。

同步记录显示读取、新增和实际更名数量。来源为空、编码重复或写入失败时整批取消。独立同步不处理账号、岗位和审批配置。每天北京时间 02:00 的 `school:sync-organization` 仍会执行完整人员同步，包括停用不再出现在快照中的已同步账号。每个环境只需运行一个 Laravel 调度器。

## 导入组织快照

系统管理员进入“学校组织同步”，上传或粘贴 UTF-8 JSON 文件。导入在一个数据库事务中完成；部门层级错误、岗位引用缺失、重复账号或邮箱冲突会拒绝整个文件。导入记录显示操作者、数量和停用人数。

```json
{
  "complete_snapshot": false,
  "departments": [
    {"code": "SCHOOL", "name": "学校", "parent_code": null},
    {"code": "IT", "name": "信息中心", "parent_code": "SCHOOL", "active": true}
  ],
  "positions": [{"code": "HEAD", "name": "部门负责人"}],
  "people": [
    {
      "account": "001",
      "name": "张老师",
      "email": "zhang@example.edu.cn",
      "department_code": "IT",
      "position_code": "HEAD",
      "active": true
    }
  ]
}
```

每次导入须包含被引用部门及其完整父级链、被引用岗位。`account` 是 CAS 登录账号，必须与学校 CAS 返回值一致。邮箱可省略；系统会为新人员生成不可投递的占位邮箱。导入不会按同名或同邮箱自动合并账号。

`complete_snapshot=false` 只更新文件中的人员。确认文件含全部在职人员后才使用 `true`，此时此前由组织导入的缺席人员会停用；手工账号不会因此停用。明确标记 `active=false` 的人员也会停用。停用账号不能登录、被新流程选为审批人或被安排为执行人。已生成的待办需要管理员转派。

岗位与采购角色的对应关系在页面上单独维护，调整后立即更新该岗位的人员角色。学校组织接口协议到位后可在 `SchoolOrganizationSync` 前接入定时拉取或推送适配器，沿用同一事务与校验规则。
