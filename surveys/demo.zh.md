---
title: MarkSurvey 演示：所有字段类型
description: 展示所有字段类型的示例问卷。
minutes: 3
---

# @welcome

![Markdown 文件变成无障碍网页表单](demo.png)

此页面是一个**普通的 Markdown 文件**，展示了 MarkSurvey 支持的所有字段类型。详见[格式说明](https://github.com/Doctorrr/php-markdown-survey/blob/main/docs/FORMAT.md)。

- 回答会自动保存。
- 切换语言不会丢失回答。

## 关于您

简短回答即可。

- [text*] name | 您的姓名 | 您希望我们如何称呼您
- [email*] email | 电子邮箱 | 仅用于回复此问卷
- [tel] phone | 电话 | 请包含国家代码

## 您的公司

- [url*] site | 主要网站 | 链接或社交媒体账号
- [urls] links | 其他链接 | 每栏填写一个链接
- [number:1-100000] employees | 员工人数 | 1 到 100000
- [select*] offer | 您销售什么？ | 请选择最主要的一项
  - products: 产品
  - services: 服务
  - both: 两者都有
- [radio] format | 您如何与客户合作？
  - online: 线上
  - offline: 线下
  - mixed: 两种方式
- [checkboxes] channels | 客户如何找到您？ | 可多选
  - search: 搜索引擎
  - ads: 广告
  - referral: 他人推荐
  - social: 社交媒体
- [checkbox] suppliers | 我们正在寻找供应商

## 您的看法

- [scale:1-5*] difficulty | 寻找新客户有多难？ | 1 表示容易，5 表示非常难
- [textarea] pain | 最困难的是什么？ | 最多 1500 个字符

## 同意

- [consent] consent | 我同意处理我的数据。请替换此文本并链接您自己的 PDF：`[政策](privacy.pdf)`
- [consent_invite] consent_invite | 服务上线时请向我发送邀请

# @thanks

您的回答已保存。此处支持 **Markdown** 和[链接](https://github.com/Doctorrr/php-markdown-survey)。

您可以在此浏览器中返回并修改回答。

# @agent-prompt

请使用工具“fill_survey”填写此页面上的问卷。
只使用您已知道或我确认过的关于我和我公司的事实。缺少的信息请问我。
不要猜测，不要勾选同意框，也不要提交表单：我会自己检查并提交。
