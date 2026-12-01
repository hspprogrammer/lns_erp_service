<?php

declare(strict_types=1);

namespace App\OpenApi;

use OpenApi\Attributes as OA;

/**
 * OpenAPI 全局声明（l5-swagger / swagger-php 7）。
 *
 * 生成：php artisan l5-swagger:generate  →  浏览器访问 /api/documentation
 * 注意：l5-swagger 12 默认 analyser 只扫 PHP8 属性（AttributeAnnotationFactory），
 * docblock 注解不会被解析，故本文件由原 @OA\* docblock 等价转换为 #[OA\*] 属性，
 * 内容与原声明完全一致（Info / SecurityScheme bearerAuth / Tag 仍在此统一收口，勿重复声明）。
 */
#[OA\Info(
    title: 'LNS 仓管系统 API',
    version: '1.0.0',
    description: '仓管系统（WMS）后端接口。统一响应体 {code,msg,data}；分页 {list,total,page,size}。认证：Authorization: Bearer {token}（Sanctum）。错误码：0 成功 / 40001 参数校验失败 / 40100 未登录或 Token 失效 / 40300 无权限 / 40301 数据权限不足（仓库越权）/ 40400 资源不存在 / 40900 业务冲突（库存不足、状态非法）/ 42900 请求过于频繁 / 50000 服务器错误。数量 DECIMAL(14,3)、金额 DECIMAL(14,2) 均以字符串传输；时间为 ISO 8601 (+08:00)。',
    contact: new OA\Contact(name: 'LNS 研发', email: 'dev@example.com'),
    license: new OA\License(name: 'MIT')
)]
#[OA\Server(url: '/', description: '当前环境')]
#[OA\SecurityScheme(securityScheme: 'bearerAuth', type: 'http', scheme: 'bearer', bearerFormat: 'JWT', description: 'POST /api/v1/auth/login 获取 token 后填入')]
#[OA\Tag(name: '认证', description: '登录、当前用户、Token 刷新')]
#[OA\Tag(name: '物料', description: '物料主数据、分类、二维码标签')]
#[OA\Tag(name: '仓库', description: '仓库与库位、供应商')]
#[OA\Tag(name: '库存', description: '库存查询、流水、调整、对账')]
#[OA\Tag(name: '入库', description: '采购入库 / 其他入库 / 调整入库')]
#[OA\Tag(name: '出库', description: '项目领料出库：申请-审批-确认')]
#[OA\Tag(name: '退库', description: '项目退库：良品入库 + 报废')]
#[OA\Tag(name: '项目', description: '项目与消耗统计')]
#[OA\Tag(name: 'BOM', description: 'BOM 版本化：草稿-发布-对比')]
#[OA\Tag(name: '采购', description: '采购单与到货登记（含直发）')]
#[OA\Tag(name: '扫码', description: '扫码解析（PC / 小程序共用）')]
#[OA\Tag(name: '系统', description: '用户、角色、权限、操作日志、枚举字典')]
class OpenApiSpec
{
    //
}
