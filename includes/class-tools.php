<?php
/**
 * WPCOM AI Bridge — 工具注册表
 *
 * @package WPCOM_AI_Bridge
 */

defined( 'ABSPATH' ) || exit;

class WPCOM_AI_Tools {

	/** Ability 命名空间。 */
	const NS = 'wpcom-ai';

	/** Ability 分类 slug。 */
	const CATEGORY = 'wpcom-ai';

	/**
	 * @return array
	 */
	public static function definitions() {
		$defs = self::all_definitions();
		// 只读模式：列表里不出现写工具（execute() 另有拦截并给出明确错误）。
		if ( self::is_read_only() ) {
			$defs = array_values(
				array_filter(
					$defs,
					function ( $def ) {
						return ! empty( $def['readonly'] );
					}
				)
			);
		}
		return $defs;
	}

	public static function all_definitions() {
		// 递归守卫：过滤器回调里若再调 definitions()/all_definitions() 会无限递归。
		static $in_filter = false;

		$defs = array(
			array(
				'name'         => 'get-site-context',
				'label'        => '获取站点上下文',
				'description'  => '获取站点上下文：WordPress/主题/框架版本、当前用户权限、设置字段目录可用性及内置文档入口。任何任务开始前先调用它确认环境，并读取返回的 wpcom://docs/usage 使用指南。',
				'handler'      => 'wpcom_ai_tool_site_context',
				'capability'   => 'read',
				'readonly'     => true,
				'input_schema' => self::schema( array() ),
			),
			array(
				'name'         => 'get-documentation',
				'label'        => '读取使用文档',
				'description'  => '读取插件内置 Markdown 使用文档。page=usage|settings|visual-editor|browser-schema|customization；usage 为任务总入口。支持 MCP Resources 的客户端也可直接 resources/read 对应的 wpcom://docs/{page}。',
				'handler'      => 'wpcom_ai_tool_documentation',
				'capability'   => 'read',
				'readonly'     => true,
				'input_schema' => self::schema(
					array(
						'page' => array( 'type' => 'string', 'enum' => array( 'usage', 'settings', 'visual-editor', 'browser-schema', 'customization' ), 'description' => '文档名，默认 usage' ),
					)
				),
			),
			array(
				'name'         => 'get-option-catalog',
				'label'        => '查询设置字段目录',
				'description'  => '查询主题设置字段定义：每个设置项的标题、所在选项卡、说明(desc)、值格式(value_type)、可选值(choices)、默认值、显隐条件(filter)。修改任何设置前必须先用它确认键名与值格式，不要凭记忆猜键名。支持 search 关键字过滤与 keys 精确查询。',
				'handler'      => 'wpcom_ai_tool_option_catalog',
				'capability'   => 'manage_options',
				'readonly'     => true,
				'input_schema' => self::schema(
					array(
						'panel'  => array( 'type' => 'string', 'enum' => array( 'theme', 'post', 'page', 'taxonomy' ), 'description' => '面板类型，默认 theme' ),
						'tax'    => array( 'type' => 'string', 'description' => 'panel=taxonomy 时的分类法 slug（category/post_tag/special/product_cat）' ),
						'search' => array( 'type' => 'string', 'description' => '按 key/标题/说明 模糊搜索' ),
						'keys'   => array( 'type' => 'array', 'items' => array( 'type' => 'string' ), 'description' => '只返回指定键' ),
					)
				),
			),
			array(
				'name'         => 'register-option-schema',
				'label'        => '注册观察到的设置schema',
				'description'  => '把从后台主题面板读取到的字段定义注册为本站会话的校验依据（1 小时过期）。get-option-catalog 报 no_catalog 时：用浏览器打开 get-site-context 返回的 admin_panel_url 并以管理员登录，从渲染出的字段（每个字段都有 name=存储键 的隐藏域）读取键名/标题/候选值/值格式，再调本工具注册。',
				'handler'      => 'wpcom_ai_tool_register_schema',
				'capability'   => 'manage_options',
				'readonly'     => false,
				'destructive'  => false,
				'input_schema' => self::schema(
					array(
						'fields' => array(
							'type'                 => 'object',
							'description'          => '{存储键: {title?, desc?, value_type?, choices?, default?, tab?, repeat_row?}}。value_type 取值见 get-option-catalog 文档；choices 为 {存储值: 显示名}',
							'additionalProperties' => true,
						),
						'replace' => array( 'type' => 'boolean', 'description' => '默认 false（与已注册的累积合并，便于逐选项卡分批注册）；true 则整体重置' ),
					),
					array( 'fields' )
				),
			),
			array(
				'name'         => 'get-theme-options',
				'label'        => '读取主题设置当前值',
				'description'  => '读取主题设置当前值（已脱敏，凭据类设置项的值不返回）。可传 keys 只取指定项，缺省返回全部。',
				'handler'      => 'wpcom_ai_tool_theme_options',
				'capability'   => 'manage_options',
				'readonly'     => true,
				'input_schema' => self::schema(
					array(
						'keys' => array( 'type' => 'array', 'items' => array( 'type' => 'string' ), 'description' => '只返回指定键，缺省返回全部' ),
					)
				),
			),
			array(
				'name'         => 'get-post-settings',
				'label'        => '读取文章设置',
				'description'  => '读取指定文章的全部自定义字段（含其他插件注册的 meta）。_wpcom_metas 已展开为 wpcom_ 前缀键（即 get_post_meta 可直接读的键名），内部噪音键已过滤。修改用 update-settings。',
				'handler'      => 'wpcom_ai_tool_post_settings',
				'capability'   => 'read',
				'readonly'     => true,
				'input_schema' => self::schema(
					array(
						'post_id' => array( 'type' => 'integer', 'description' => '文章 ID' ),
					),
					array( 'post_id' )
				),
			),
			array(
				'name'         => 'get-term-settings',
				'label'        => '读取分类设置',
				'description'  => '读取指定分类/标签/专题（含自定义分类）的全部自定义字段。_wpcom_metas 已展开为 wpcom_ 前缀键，其余 meta 原样返回。修改用 update-settings（term_id + taxonomy + settings）。',
				'handler'      => 'wpcom_ai_tool_term_settings',
				'capability'   => 'read',
				'readonly'     => true,
				'input_schema' => self::schema(
					array(
						'term_id'  => array( 'type' => 'integer', 'description' => '分类项 ID' ),
						'taxonomy' => array( 'type' => 'string', 'description' => '分类法 slug，可选' ),
					),
					array( 'term_id' )
				),
			),
			array(
				'name'         => 'list-registered-modules',
				'label'        => '列出可用页面模块',
				'description'  => '列出可视化编辑器可用模块（模块目录）。模块来自运行时注册表 apply_filters("wpcom_modules")，因此不同主题/子主题的模块集合各不相同，子主题新增模块也会自动出现。默认（detail=summary）返回 id、名称、图标、缩略图地址、字段名清单；传 type 指定单个模块或 detail=schema 时返回完整字段定义（标题/说明/值格式/候选值/默认值/data_source/可写键）。做页面模块前先调用本工具，再用 type 取该模块的 schema，不要凭记忆猜模块 id 或字段名。',
				'handler'      => 'wpcom_ai_tool_list_modules',
				'capability'   => 'customize',
				'readonly'     => true,
				'input_schema' => self::schema(
					array(
						'type'   => array( 'type' => 'string', 'description' => '只返回该模块的完整 schema（等价 get-module-schema）' ),
						'detail' => array( 'type' => 'string', 'enum' => array( 'summary', 'schema' ), 'description' => 'summary=列表摘要（默认）；schema=全部模块都带完整字段定义' ),
					)
				),
			),
			array(
				'name'         => 'get-content-options',
				'label'        => '获取字段候选项数据',
				'description'  => '模块字段里引用站内既有数据的控件（分类下拉 cat/cs/cm、页面选择 page、附件上传 at/u、图标 ic、我的模块 mid）需要真实数据才能填值。按 kind 取数据：taxonomy（分类法及其分类项 id=>名称）、post（指定 post_type 的文章 id=>标题）、page_module（我的模块 id=>标题）、attachment（附件 id=>图片 URL，可用 ids 精确取、用 search 按文件名搜、用 source 按来源筛选；站内没有的图片用 upload-attachment 新增）、icon（图标库名称列表，值写法 前缀:名称）。schema 中字段的 data_source 会指明该字段该取哪种 kind。',
				'handler'      => 'wpcom_ai_tool_content_options',
				'capability'   => 'edit_posts',
				'readonly'     => true,
				'input_schema' => self::schema(
					array(
						'kind'      => array( 'type' => 'string', 'enum' => array( 'taxonomy', 'post', 'attachment', 'icon', 'page_module', 'all' ), 'description' => '数据类型，默认 all（全部）' ),
						'taxonomy'  => array( 'type' => 'string', 'description' => 'kind=taxonomy 时的分类法 slug，如 category / post_tag / event_type' ),
						'post_type' => array( 'type' => 'string', 'description' => 'kind=post 时的文章类型，默认 post（页面用 page）' ),
						'search'    => array( 'type' => 'string', 'description' => '标题/文件名/图标名关键字' ),
						'ids'       => array( 'type' => 'array', 'items' => array( 'type' => 'integer' ), 'description' => 'kind=attachment 时精确取这些附件 ID 的 URL' ),
						'source'    => array( 'type' => 'string', 'enum' => array( 'mcp', 'import', 'manual', 'other' ), 'description' => 'kind=attachment 时按来源筛选（manual 含未标记的历史附件）' ),
						'prefix'    => array( 'type' => 'string', 'description' => 'kind=icon 时的图标库前缀：mti / fa / if / ri' ),
						'limit'     => array( 'type' => 'integer', 'description' => '返回条数上限，默认 100，最大 500' ),
						'format'    => array( 'type' => 'string', 'enum' => array( 'map', 'list' ), 'description' => 'map=id=>名称（默认）；list=[{value,label}]' ),
					),
					array( 'kind' )
				),
			),
			array(
				'name'         => 'get-module-schema',
				'label'        => '查询模块字段定义',
				'description'  => '获取指定模块类型的完整字段定义：字段名、标题、说明、值格式、候选值（含图片型选项的图片地址）、默认值、显隐条件、UI 形态、data_source（该字段需要哪类真实数据）、defaults（新增模块时的初始 settings）与 writable_settings_keys（允许写入的键）。配置模块 settings 前必须调用，写入未知字段会被服务端拒绝。',
				'handler'      => 'wpcom_ai_tool_module_schema',
				'capability'   => 'customize',
				'readonly'     => true,
				'input_schema' => self::schema(
					array(
						'type' => array( 'type' => 'string', 'description' => '模块类型 id，如 carousel-posts' ),
					),
					array( 'type' )
				),
			),
			array(
				'name'         => 'get-page-modules',
				'label'        => '读取页面模块树',
				'description'  => '读取页面（可视化编辑器页）的模块树。full=false 返回摘要（id/type/层级/标题）；full=true 附带每个模块完整 settings 与原始结构 raw——修改模块时取 raw、在其上改、再整树写回。',
				'handler'      => 'wpcom_ai_tool_page_modules',
				'capability'   => 'customize',
				'readonly'     => true,
				'input_schema' => self::schema(
					array(
						'post_id' => array( 'type' => 'integer', 'description' => '页面 ID' ),
						'full'    => array( 'type' => 'boolean', 'description' => '是否返回完整 settings 与 raw，默认 false' ),
					),
					array( 'post_id' )
				),
			),
			array(
				'name'         => 'plan-theme-option-change',
				'label'        => '生成设置变更计划',
				'description'  => '为主题设置变更生成计划：按字段目录校验值格式/候选值/重复器一致性，返回 diff（含设置项标题、说明、旧值→新值）。不写入。必须把 diff 展示给用户确认后，再调用 update-theme-options。',
				'handler'      => 'wpcom_ai_tool_plan_option_change',
				'capability'   => 'manage_options',
				'readonly'     => true,
				'input_schema' => self::schema(
					array(
						'changes' => array( 'type' => 'object', 'description' => '要修改的设置项 {key: value}，值格式须符合目录 value_type', 'additionalProperties' => true ),
					),
					array( 'changes' )
				),
			),
			array(
				'name'         => 'update-theme-options',
				'label'        => '写入主题设置',
				'description'  => '写入主题设置（按键合并，自动备份，触发保存后处理，记审计日志）。必须两步：先 dry_run=true 取得 diff 与 plan_token，把 diff 展示给用户确认后，再带 dry_run=false、confirmed=true、同一个 plan_token 和 base_revision 正式写入。plan_token 与写入内容绑定，base_revision 防止覆盖 dry-run 后他人的修改。校验失败会拒绝写入。返回 backup_id 供回滚。注意 head_code/footer_code 等代码类字段需要 unfiltered_html 能力。',
				'handler'      => 'wpcom_ai_tool_update_options',
				'capability'   => 'manage_options',
				'readonly'     => false,
				'destructive'  => true,
				'input_schema' => self::schema(
					array(
						'changes'    => array( 'type' => 'object', 'description' => '要修改的设置项 {key: value}', 'additionalProperties' => true ),
						'base_revision' => array( 'type' => 'string', 'description' => '正式写入必填：dry_run 返回的当前设置 revision，不匹配时重新生成计划' ),
						'dry_run'    => array( 'type' => 'boolean', 'description' => '默认 true（只校验不写入，返回 plan_token）' ),
						'confirmed'  => array( 'type' => 'boolean', 'description' => '正式写入必须为 true，表示已向用户展示 diff 并取得同意' ),
						'plan_token' => array( 'type' => 'string', 'description' => '正式写入必填：dry_run 返回的令牌，服务端据此校验写入内容与已确认的 diff 一致' ),
					),
					array( 'changes' )
				),
			),
			array(
				'name'         => 'update-page-modules',
				'label'        => '写入页面模块',
				'description'  => '整树替换页面模块（自动备份，记审计日志）。推荐流程：1) list-registered-modules 选模块 id；2) 用 type 取该模块 schema（字段键、说明、值格式、defaults）；3) 需要分类/附件/图标等真实数据时调 get-content-options；4) get-page-modules(full=true) 取 raw 与 revision；5) 在 raw 上改（新增模块用 {type,id,settings}，settings 可先用 schema 的 defaults）；6) 带 base_revision 做 dry_run=true，取得 diff 与 plan_token → 7) 把 diff 展示给用户确认 → 带同一 base_revision 与 plan_token、dry_run=false、confirmed=true 写入。正式写入必须带 base_revision（防覆盖他人改动）与 plan_token（防确认与写入不一致）。服务端校验模块类型已注册、settings 无未知字段、id 唯一、树规模上限，落库为 JSON 字符串并自动清缓存。',
				'handler'      => 'wpcom_ai_tool_update_page_modules',
				'capability'   => 'customize',
				'readonly'     => false,
				'destructive'  => true,
				'input_schema' => self::schema(
					array(
						'post_id'   => array( 'type' => 'integer', 'description' => '页面 ID' ),
						'modules'   => array( 'type' => 'array', 'description' => '完整模块树（在 get-page-modules 的 raw 上修改）', 'items' => array( 'type' => 'object' ) ),
						'base_revision' => array( 'type' => 'string', 'description' => 'get-page-modules 返回的 revision。正式写入必填：不匹配说明页面在读取后被他人改动，会拒绝写入' ),
						'dry_run'   => array( 'type' => 'boolean', 'description' => '默认 true（返回 diff 与 plan_token）' ),
						'confirmed' => array( 'type' => 'boolean', 'description' => '正式写入必须为 true' ),
						'plan_token' => array( 'type' => 'string', 'description' => '正式写入必填：dry_run 返回的令牌，绑定 post_id 与模块树内容' ),
					),
					array( 'post_id', 'modules' )
				),
			),
			array(
				'name'         => 'get-page-css',
				'label'        => '读取页面自定义CSS',
				'description'  => '读取页面（可视化编辑器页）的自定义 CSS 全文（保真，不截断）与 revision。修改 CSS 前先读当前内容，再基于它增量修改后写回，避免盲写覆盖；写回时带上这里的 revision 作为 base_revision。',
				'handler'      => 'wpcom_ai_tool_get_page_css',
				'capability'   => 'customize',
				'readonly'     => true,
				'input_schema' => self::schema(
					array(
						'post_id' => array( 'type' => 'integer', 'description' => '页面 ID' ),
					),
					array( 'post_id' )
				),
			),
			array(
				'name'         => 'update-page-css',
				'label'        => '写入页面自定义CSS',
				'description'  => '写入页面自定义 CSS（整体替换，自动备份，记审计日志）。先用 get-page-css 取全文与 revision，在其上增量修改；带 base_revision 做 dry_run=true 取得行级 diff 与 plan_token，展示给用户确认后带同一 base_revision 与 plan_token、dry_run=false、confirmed=true 写入。允许 @import、站外资源和 data 图片；禁止 expression(/javascript:/</style>/behavior:/-moz-binding，上限 200KB。与页面模块一致，需要 customize；已有目标还需 edit_post，无需 edit_css。',
				'handler'      => 'wpcom_ai_tool_update_page_css',
				'capability'   => 'customize',
				'readonly'     => false,
				'destructive'  => true,
				'input_schema' => self::schema(
					array(
						'post_id'   => array( 'type' => 'integer', 'description' => '页面 ID' ),
						'css'       => array( 'type' => 'string', 'description' => '完整 CSS 内容（整体替换）' ),
						'base_revision' => array( 'type' => 'string', 'description' => 'get-page-css 返回的 revision。正式写入必填，防覆盖他人改动' ),
						'dry_run'   => array( 'type' => 'boolean', 'description' => '默认 true（返回 diff 与 plan_token）' ),
						'confirmed' => array( 'type' => 'boolean', 'description' => '正式写入必须为 true' ),
						'plan_token' => array( 'type' => 'string', 'description' => '正式写入必填：dry_run 返回的令牌，绑定 post_id 与 CSS 内容' ),
					),
					array( 'post_id', 'css' )
				),
			),
			array(
				'name'         => 'export-theme-snapshot',
				'label'        => '导出主题配置快照',
				'description'  => '导出主题配置快照：全部设置当前值（脱敏）、菜单位置、边栏小工具数量、首页设置。用于备份记录或迁移参考。',
				'handler'      => 'wpcom_ai_tool_snapshot',
				'capability'   => 'manage_options',
				'readonly'     => true,
				'input_schema' => self::schema( array() ),
			),
			array(
				'name'         => 'list-backups',
				'label'        => '列出自动备份',
				'description'  => '列出本插件创建的自动备份（主题设置/页面模块/页面CSS），含时间、类型与影响范围。',
				'handler'      => 'wpcom_ai_tool_list_backups',
				'capability'   => 'manage_options',
				'readonly'     => true,
				'input_schema' => self::schema( array() ),
			),
			array(
				'name'         => 'list-audit-log',
				'label'        => '查询写入审计日志',
				'description'  => '查询写入审计日志：时间、用户、工具、目标对象、内容指纹、backup_id 与结果。默认返回最近 50 条。',
				'handler'      => 'wpcom_ai_tool_list_audit',
				'capability'   => 'manage_options',
				'readonly'     => true,
				'input_schema' => self::schema(
					array(
						'limit'   => array( 'type' => 'integer', 'description' => '返回条数，默认 50，最大 200' ),
						'tool'    => array( 'type' => 'string', 'description' => '只返回该工具的记录，如 update-page-modules' ),
						'post_id' => array( 'type' => 'integer', 'description' => '只返回涉及该页面/文章的记录' ),
					)
				),
			),
			array(
				'name'         => 'upload-attachment',
				'label'        => '上传图片附件',
				'description'  => '把图片上传/导入到媒体库并标记来源为 MCP。支持单张 url 或 items 批量（≤20，每项 {url,title,alt,caption}）。远程地址走侧载下载，按源地址去重（已存在则复用，duplicate=true 强制新建）。上传后 post_author 自动是当前鉴权用户，媒体库「来源」列显示 MCP。post_id 可把附件关联到指定文章（需 edit_post 权限）。两步：dry_run=true 取计划与 plan_token → 展示确认 → dry_run=false + confirmed=true + plan_token 正式上传。允许类型取站点白名单，返回附件 ID 后可直接写入模块 settings 的图片字段。',
				'handler'      => 'wpcom_ai_tool_upload_attachment',
				'capability'   => 'upload_files',
				'readonly'     => false,
				'destructive'  => false,
				'input_schema' => self::schema(
					array(
						'url'        => array( 'type' => 'string', 'description' => '单张图片地址（http/https）' ),
						'items'      => array(
							'type'  => 'array',
							'items' => array(
								'type'                 => 'object',
								'properties'           => array(
									'url'     => array( 'type' => 'string' ),
									'title'   => array( 'type' => 'string' ),
									'alt'     => array( 'type' => 'string' ),
									'caption' => array( 'type' => 'string' ),
								),
								'required'             => array( 'url' ),
								'additionalProperties' => false,
							),
							'description' => '批量条目（≤20），与 url 二选一',
						),
						'title'      => array( 'type' => 'string', 'description' => '单张模式的标题' ),
						'alt'        => array( 'type' => 'string', 'description' => '单张模式的替代文本' ),
						'caption'    => array( 'type' => 'string', 'description' => '单张模式的说明' ),
						'post_id'    => array( 'type' => 'integer', 'description' => '关联文章 ID，默认 0（独立附件）' ),
						'duplicate'  => array( 'type' => 'boolean', 'description' => 'true 跳过去重，强制新建' ),
						'dry_run'    => array( 'type' => 'boolean', 'description' => '默认 true（只返回上传计划与 plan_token）' ),
						'confirmed'  => array( 'type' => 'boolean', 'description' => '正式上传必须为 true' ),
						'plan_token' => array( 'type' => 'string', 'description' => '正式上传必填：dry_run 返回的令牌' ),
					)
				),
			),
			array(
				'name'         => 'set-attachment-source',
				'label'        => '标记附件来源',
				'description'  => '批量给媒体库附件写「来源」标记（mcp / import / manual / other），并可同时回填上传者（author_id，用于历史脚本导入造成的 post_author=0 空白）。ids 指定附件，或 unassigned=true 直接选取所有无作者附件（≤200）。两步：dry_run=true 取计划与 plan_token → 确认 → dry_run=false + confirmed=true + plan_token 写入。需要 upload_files 与 edit_others_posts 权限。',
				'handler'      => 'wpcom_ai_tool_set_attachment_source',
				'capability'   => 'upload_files',
				'readonly'     => false,
				'destructive'  => false,
				'input_schema' => self::schema(
					array(
						'ids'        => array( 'type' => 'array', 'items' => array( 'type' => 'integer' ), 'description' => '附件 ID 数组' ),
						'unassigned' => array( 'type' => 'boolean', 'description' => 'true = 选取所有无作者附件' ),
						'source'     => array( 'type' => 'string', 'enum' => array( 'mcp', 'import', 'manual', 'other' ), 'description' => '来源标记，默认 mcp' ),
						'author_id'  => array( 'type' => 'integer', 'description' => '回填的上传者用户 ID，0 = 不改作者' ),
						'dry_run'    => array( 'type' => 'boolean', 'description' => '默认 true' ),
						'confirmed'  => array( 'type' => 'boolean', 'description' => '正式写入必须为 true' ),
						'plan_token' => array( 'type' => 'string', 'description' => '正式写入必填' ),
					)
				),
			),
			array(
				'name'         => 'create-content',
				'label'        => '新建文章/页面/分类',
				'description'  => '新建内容对象（记审计日志，可回滚）。kind=post|page|term：post/page 建文章或页面（post_type 支持自定义类型），term 建分类项（taxonomy 支持自定义分类法）。参数：title（kind=term 用 name）、content 正文、excerpt 摘要、status（默认 draft，非草稿需发布能力）、slug 别名、parent 父级 ID；kind=page 用 template 指定页面模板，template=visual 自动取主题的「可视化编辑器」模板，dry-run 会返回可用模板清单；挂载分类用 taxonomies={分类法:[term_id或名称]}（自定义分类法同样支持），categories/tags 是 category/post_tag 的便捷参数；settings={key:value} 写自定义字段（key 为真实 meta 键名）；thumbnail=附件 ID 设特色图。按名称新建分类项需 manage_terms。kind=term 用 taxonomy（默认 category）与 description，同名自动复用。两步：dry_run=true 取创建计划与 plan_token → 展示确认 → dry_run=false + confirmed=true + plan_token 正式创建。建可视化页面后接 update-page-modules 写模块树。删除、批量改状态等仍可用站点标准 REST API（同一应用程序密码）。',
				'handler'      => 'wpcom_ai_tool_create_content',
				'capability'   => 'edit_posts',
				'readonly'     => false,
				'destructive'  => false,
				'input_schema' => self::schema(
					array(
						'kind'        => array( 'type' => 'string', 'enum' => array( 'post', 'page', 'term' ), 'description' => '对象类型，默认 post' ),
						'title'       => array( 'type' => 'string', 'description' => '标题' ),
						'name'        => array( 'type' => 'string', 'description' => '分类项名称（kind=term）' ),
						'content'     => array( 'type' => 'string', 'description' => '正文 HTML' ),
						'excerpt'     => array( 'type' => 'string', 'description' => '摘要' ),
						'status'      => array( 'type' => 'string', 'enum' => array( 'draft', 'publish', 'pending', 'private' ), 'description' => '默认 draft' ),
						'slug'        => array( 'type' => 'string', 'description' => '别名，留空按标题自动生成' ),
						'post_type'   => array( 'type' => 'string', 'description' => 'kind=post 的自定义文章类型' ),
						'template'    => array( 'type' => 'string', 'description' => 'kind=page 的模板文件名，visual=可视化编辑器模板' ),
						'parent'      => array( 'type' => 'integer', 'description' => '父级 ID（子页面 / 子分类项）' ),
						'taxonomy'    => array( 'type' => 'string', 'description' => 'kind=term 的分类法，默认 category' ),
						'description' => array( 'type' => 'string', 'description' => 'kind=term 的描述' ),
						'categories'  => array( 'type' => 'array', 'items' => array( 'type' => 'integer' ), 'description' => '挂载的分类项 ID 数组（category 便捷参数）' ),
						'tags'        => array( 'type' => 'array', 'items' => array( 'type' => 'string' ), 'description' => '挂载的标签名数组（不存在则新建）' ),
						'taxonomies'  => array( 'type' => 'object', 'additionalProperties' => array( 'type' => 'array' ), 'description' => '任意分类法挂载 {event_type:[12,"新名称"]}，值项数字按 term_id、字符串按名称' ),
						'settings'    => array( 'type' => 'object', 'additionalProperties' => true, 'description' => '自定义字段 {key: value}，key 为真实 meta 键名（如 wpcom_sidebar / _event_time / views）；不可直写内部键 _wpcom_metas / _page_modules，wpcom_css 可设置当前页面 CSS' ),
						'thumbnail'   => array( 'type' => 'integer', 'description' => '特色图附件 ID（需 upload_files）' ),
						'dry_run'     => array( 'type' => 'boolean', 'description' => '默认 true（返回计划与 plan_token）' ),
						'confirmed'   => array( 'type' => 'boolean', 'description' => '正式创建必须为 true' ),
						'plan_token'  => array( 'type' => 'string', 'description' => '正式创建必填：dry_run 返回的令牌' ),
					)
				),
			),
			array(
				'name'         => 'update-settings',
				'label'        => '写入设置选项',
				'description'  => '修改已有文章/页面或分类项（category/post_tag/自定义分类）的自定义字段与分类挂载（自动备份，记审计）。post_id 或 term_id+taxonomy 二选一。settings 键名即真实 meta 键（如 views），值为 null 删除该键。post 目标可同时用 categories/tags/taxonomies 更新分类挂载，也可只传分类参数；空数组表示清空对应挂载。字段含义可参考 get-option-catalog 与 get-post-settings 返回。两步：dry_run=true 取 diff、base_revision 与 plan_token → 展示确认 → dry_run=false + confirmed=true + base_revision + plan_token 写入。需要目标对象的 edit_post 或 edit_term 权限。',
				'handler'      => 'wpcom_ai_tool_update_settings',
				'capability'   => 'read',
				'readonly'     => false,
				'destructive'  => true,
				'input_schema' => self::schema(
					array(
						'post_id'    => array( 'type' => 'integer', 'description' => '文章/页面 ID（与 term_id 二选一）' ),
						'term_id'    => array( 'type' => 'integer', 'description' => '分类项 ID（与 post_id 二选一）' ),
						'taxonomy'   => array( 'type' => 'string', 'description' => 'term_id 的分类法，如 category/post_tag/event_type' ),
						'settings'   => array( 'type' => 'object', 'additionalProperties' => true, 'description' => '{key: value}，key 为真实 meta 键名（如 wpcom_sidebar / _event_time / views），value 为 null 删除该键；不可直写 _wpcom_metas / _page_modules' ),
						'categories' => array( 'type' => 'array', 'items' => array( 'type' => 'integer' ), 'description' => 'post 目标：替换分类挂载（category 便捷参数）' ),
						'tags'       => array( 'type' => 'array', 'items' => array( 'type' => 'string' ), 'description' => 'post 目标：替换标签（不存在则新建）' ),
						'taxonomies' => array( 'type' => 'object', 'additionalProperties' => array( 'type' => 'array' ), 'description' => 'post 目标：任意分类法挂载 {event_type:[12,"新名称"]}，值项数字按 term_id、字符串按名称' ),
						'base_revision' => array( 'type' => 'string', 'description' => '正式写入必填：dry_run 返回的目标对象 revision' ),
						'dry_run'    => array( 'type' => 'boolean', 'description' => '默认 true（返回 diff 与 plan_token）' ),
						'confirmed'  => array( 'type' => 'boolean', 'description' => '正式写入必须为 true' ),
						'plan_token' => array( 'type' => 'string', 'description' => '正式写入必填：dry_run 返回的令牌' ),
					)
				),
			),
			array(
				'name'         => 'restore-backup',
				'label'        => '从备份回滚',
				'description'  => '从备份回滚。先 dry_run=true 取回滚计划与 plan_token，确认后带 dry_run=false、confirmed=true 和 plan_token 正式回滚。回滚前自动保存当前状态，返回 undo_backup_id。每次回滚都按备份类型重新检查当前用户对目标对象的权限。',
				'handler'      => 'wpcom_ai_tool_restore_backup',
				'capability'   => 'edit_others_posts',
				'readonly'     => false,
				'destructive'  => true,
				'input_schema' => self::schema(
					array(
						'backup_id' => array( 'type' => 'string', 'description' => 'list-backups 或写入结果返回的备份 ID' ),
						'dry_run'   => array( 'type' => 'boolean', 'description' => '默认 true，只返回回滚计划与 plan_token' ),
						'confirmed' => array( 'type' => 'boolean', 'description' => '正式回滚必须为 true' ),
						'plan_token' => array( 'type' => 'string', 'description' => '正式回滚必填，来自 dry_run' ),
					),
					array( 'backup_id' )
				),
			),
		);

		/**
		 * 过滤工具注册表（**两个出口同时生效**）。
		 *
		 * 移除条目即彻底禁用某工具；也可改 capability / readonly。
		 *
		 * @param array $defs 工具定义列表。
		 */
		if ( ! $in_filter ) {
			$in_filter = true;
			$defs      = apply_filters( 'wpcom_ai_tool_definitions', $defs );
			$in_filter = false;
		}
		return is_array( $defs ) ? array_values( $defs ) : array();
	}

	/**
	 * 站点是否处于只读模式。
	 *
	 * @return bool
	 */
	public static function is_read_only() {
		return 'read_only' === get_option( 'wpcom_ai_bridge_mode', 'read_write' );
	}

	/**
	 * 轻量 JSON Schema 校验。
	 *
	 * 覆盖实际用到的子集：type / required / additionalProperties:false / enum / items。
	 * 不引入 composer 依赖；Abilities 出口仍由核心做完整校验。
	 *
	 * @param array $def  工具定义。
	 * @param array $args 入参。
	 * @return string[] 错误列表（空=通过）。
	 */
	public static function validate_input( $def, $args ) {
		$schema = isset( $def['input_schema'] ) ? $def['input_schema'] : array();
		if ( ! is_array( $schema ) || ! $schema ) {
			return array();
		}
		$errors = array();

		$check = function ( $schema, $value, $path ) use ( &$check, &$errors ) {
			$type = isset( $schema['type'] ) ? $schema['type'] : '';

			switch ( $type ) {
				case 'object':
					if ( null !== $value && ! is_array( $value ) ) {
						$errors[] = "{$path} 需要对象";
						return;
					}
					$value = is_array( $value ) ? $value : array();
					$props = isset( $schema['properties'] ) && is_array( $schema['properties'] ) ? $schema['properties'] : array();
					$req   = isset( $schema['required'] ) ? (array) $schema['required'] : array();

					foreach ( $req as $rk ) {
						if ( ! array_key_exists( $rk, $value ) ) {
							$errors[] = "缺少必填参数 {$path}{$rk}";
						}
					}
					$allow_extra = ! isset( $schema['additionalProperties'] ) || false !== $schema['additionalProperties'];
					foreach ( $value as $vk => $vv ) {
						if ( isset( $props[ $vk ] ) ) {
							$check( $props[ $vk ], $vv, $path . $vk . '.' );
						} elseif ( ! $allow_extra ) {
							$errors[] = "未知参数 {$path}{$vk}（可用: " . implode( ', ', array_keys( $props ) ) . '）';
						}
					}
					return;

				case 'array':
					if ( ! is_array( $value ) ) {
						$errors[] = "{$path} 需要数组";
						return;
					}
					if ( isset( $schema['items'] ) ) {
						$i = 0;
						foreach ( $value as $item ) {
							$check( $schema['items'], $item, $path . '[' . $i . '].' );
							$i++;
						}
					}
					return;

				case 'integer':
					if ( is_string( $value ) && '' !== $value && ctype_digit( $value ) ) {
						return;
					}
					if ( ! is_int( $value ) ) {
						$errors[] = "{$path} 需要整数";
					}
					return;

				case 'number':
					if ( ! is_numeric( $value ) ) {
						$errors[] = "{$path} 需要数字";
					}
					return;

				case 'boolean':
					if ( ! is_bool( $value ) ) {
						$errors[] = "{$path} 需要布尔值";
					}
					return;

				case 'string':
					if ( ! is_string( $value ) ) {
						$errors[] = "{$path} 需要字符串";
						return;
					}
					break;

				default:
					break;
			}

			if ( ! empty( $schema['enum'] ) && is_array( $schema['enum'] ) ) {
				$ok = false;
				foreach ( $schema['enum'] as $allowed ) {
					if ( (string) $allowed === (string) $value ) {
						$ok = true;
						break;
					}
				}
				if ( ! $ok ) {
					$errors[] = $path . ' 取值必须是: ' . implode( ' / ', array_map( 'strval', $schema['enum'] ) );
				}
			}
		};

		$check( $schema, $args, '' );

		return array_slice( $errors, 0, 20 );
	}

	/**
	 * 构造 JSON Schema（object 型）。
	 *
	 * 无必填参数时附带顶层 default（空对象）：Abilities API 的 normalize_input()
	 * 在调用方未传输入（null）时会取该 default，避开「input 的类型不是 object」校验失败。
	 * 有必填参数时不设 default，让缺参调用正常报错。
	 *
	 * @param array $properties 属性定义。
	 * @param array $required   必填属性名。
	 * @return array
	 */
	private static function schema( $properties, $required = array() ) {
		$schema = array(
			'type'                 => 'object',
			'properties'           => $properties ? $properties : new stdClass(),
			'additionalProperties' => false,
		);
		if ( $required ) {
			$schema['required'] = $required;
		} else {
			$schema['default'] = new stdClass();
		}
		return $schema;
	}

	public static function ability_name( $short ) {
		return self::NS . '/' . $short;
	}

	public static function mcp_name( $short ) {
		return self::NS . '-' . $short;
	}

	/**
	 * 按短名 / ability 全名 / MCP 工具名查定义。
	 *
	 * @param string $name 任一形式的名称。
	 * @return array|null
	 */
	public static function find( $name ) {
		$name = (string) $name;
		if ( in_array( $name, array( 'update-post-settings', 'wpcom-ai/update-post-settings', 'wpcom-ai-update-post-settings' ), true ) ) {
			$name = 'update-settings';
		}
		foreach ( self::all_definitions() as $def ) {
			if ( $name === $def['name']
				|| $name === self::ability_name( $def['name'] )
				|| $name === self::mcp_name( $def['name'] ) ) {
				return $def;
			}
		}
		return null;
	}

	public static function ability_names() {
		$names = array();
		foreach ( self::definitions() as $def ) {
			$names[] = self::ability_name( $def['name'] );
		}
		return $names;
	}

	/**
	 * 执行工具：调用 handler，把其 throw 的响应载体转为「返回值或 WP_Error」。
	 * 这是 Abilities execute_callback 与自带 MCP 端点共用的唯一执行入口。
	 *
	 * @param array $def   工具定义。
	 * @param mixed $input 输入（数组或 null）。
	 * @return mixed|WP_Error 成功返回脱敏后的结果；失败返回 WP_Error。
	 */
	public static function execute( $def, $input = null ) {
		self::load_handlers();

		$args = is_array( $input ) ? $input : array();

		// 只读模式：写工具一律拒绝（两个出口共用此入口）。
		if ( self::is_read_only() && empty( $def['readonly'] ) ) {
			return new WP_Error(
				'wpcom_ai_read_only',
				'站点当前为只读模式，写操作已被禁用（后台「设置 → WPCOM AI 接口」可切换）。',
				array( 'code' => 'wpcom_ai_read_only' )
			);
		}

		// 参数契约校验。
		$schema_errors = self::validate_input( $def, $args );
		if ( $schema_errors ) {
			return new WP_Error(
				'bad_args',
				'参数校验未通过',
				array( 'code' => 'bad_args', 'errors' => $schema_errors )
			);
		}

		if ( ! is_callable( $def['handler'] ) ) {
			return new WP_Error( 'wpcom_ai_no_handler', "工具 {$def['name']} 的实现缺失" );
		}

		try {
			call_user_func( $def['handler'], $args );
			// handler 必定通过 wpcom_ai_ok / wpcom_ai_fail 结束，走到这里属异常。
			return new WP_Error( 'wpcom_ai_no_result', "工具 {$def['name']} 未返回结果" );
		} catch ( WPCOM_AI_Response $resp ) {
			if ( $resp->ok ) {
				return $resp->payload;
			}
			$message = isset( $resp->payload['error'] ) ? $resp->payload['error'] : '执行失败';
			$code    = isset( $resp->payload['code'] ) ? $resp->payload['code'] : 'wpcom_ai_error';
			return new WP_Error( $code, $message, $resp->payload );
		} catch ( Throwable $e ) {
			// 异常信息可能含路径/SQL，出站前先脱敏。
			$msg = WPCOM_AI_Sanitizer::clean( $e->getMessage() );
			error_log( sprintf( '[wpcom-ai-bridge] tool %s exception: %s in %s:%d', $def['name'], $e->getMessage(), $e->getFile(), $e->getLine() ) );
			return new WP_Error( 'wpcom_ai_exception', '工具执行异常: ' . $msg );
		}
	}

	public static function load_handlers() {
		static $loaded = false;
		if ( $loaded ) {
			return;
		}
		require_once WPCOM_AI_BRIDGE_DIR . 'includes/class-sanitizer.php';
		require_once WPCOM_AI_BRIDGE_DIR . 'includes/class-schema.php';
		require_once WPCOM_AI_BRIDGE_DIR . 'includes/class-catalog.php';
		require_once WPCOM_AI_BRIDGE_DIR . 'includes/class-handlers.php';
		$loaded = true;
	}
}
