<?php exit;

/* 供需实体登记进 AI 翻译注册表（外挂 provider 参考实现）；必须 new 真实实例，容器 get 返回延迟代理 */
$this->add(new \Plugins\uub_sms_bazaar\Services\SmsBazaarTranslateProvider($this->container));
