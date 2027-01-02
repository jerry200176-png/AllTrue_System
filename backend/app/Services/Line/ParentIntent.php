<?php

namespace App\Services\Line;

/**
 * #6440 step 2: pure rule-based intent classifier for parent LINE messages.
 *
 * No LLM, no DB, no network. Classifies one parent text into:
 *   schedule | attendance | balance | unpaid | leave | makeup | other
 *
 * Risk tiering (#6440 L3): any billing dispute, refund/termination, complaint,
 * or student physical/mental wellbeing signal always routes to `other` with
 * `'handoff'` in `matched` so a human handles it.
 *
 * Confidence is `'low'` when two or more intents match, when only ambiguous
 * keywords match, or when nothing matches.
 */
final class ParentIntent
{
    public const INTENT_SCHEDULE = 'schedule';
    public const INTENT_ATTENDANCE = 'attendance';
    public const INTENT_BALANCE = 'balance';
    public const INTENT_UNPAID = 'unpaid';
    public const INTENT_LEAVE = 'leave';
    public const INTENT_MAKEUP = 'makeup';
    public const INTENT_OTHER = 'other';

    public const CONFIDENCE_HIGH = 'high';
    public const CONFIDENCE_LOW = 'low';

    public const HANDOFF_TAG = 'handoff';

    /** @var array<string, int> */
    private const INTENT_PRIORITY = [
        self::INTENT_SCHEDULE => 0,
        self::INTENT_ATTENDANCE => 1,
        self::INTENT_BALANCE => 2,
        self::INTENT_UNPAID => 3,
        self::INTENT_LEAVE => 4,
        self::INTENT_MAKEUP => 5,
        self::INTENT_OTHER => 6,
    ];

    /** @var list<string> */
    public const INTENTS = [
        self::INTENT_SCHEDULE,
        self::INTENT_ATTENDANCE,
        self::INTENT_BALANCE,
        self::INTENT_UNPAID,
        self::INTENT_LEAVE,
        self::INTENT_MAKEUP,
        self::INTENT_OTHER,
    ];

    /** Common Simplified -> Traditional character map so parent input variants match uniformly. */
    private const SIMPLIFIED_TO_TRADITIONAL = [
        '课' => '課', '请' => '請', '补' => '補', '缴' => '繳', '学' => '學',
        '费' => '費', '几' => '幾', '点' => '點', '签' => '簽', '迟' => '遲',
        '发' => '發', '烧' => '燒', '伤' => '傷', '师' => '師', '账' => '帳',
        '帐' => '帳', '单' => '單', '问' => '問', '什' => '什', '么' => '麼',
        '时' => '時', '还' => '還', '没' => '沒', '转' => '轉', '汇' => '匯',
        '习' => '習', '调' => '調', '换' => '換', '录' => '錄', '纪' => '紀',
        '记' => '記', '错' => '錯', '争' => '爭', '议' => '議', '诉' => '訴',
        '忧' => '憂', '郁' => '鬱', '焦' => '焦', '虑' => '慮', '绪' => '緒',
        '压' => '壓', '医' => '醫', '院' => '院', '诊' => '診', '过' => '過',
        '复' => '複', '重' => '重', '数' => '數', '余' => '餘', '节' => '節',
        '这' => '這', '周' => '週', '礼' => '禮', '吗' => '嗎', '呢' => '呢',
        '来' => '來', '进' => '進', '离' => '離', '开' => '開', '约' => '約',
        '排' => '排', '办' => '辦', '无' => '無', '给' => '給', '帮' => '幫',
        '个' => '個', '钱' => '錢', '号' => '號', '据' => '據', '票' => '票',
        '对' => '對', '骂' => '罵', '态' => '態', '张' => '張',
        '谱' => '譜', '气' => '氣', '满' => '滿', '专' => '專', '业' => '業',
        '检' => '檢', '举' => '舉', '评' => '評', '经' => '經', '确' => '確',
        '呕' => '嘔', '肠' => '腸', '溃' => '潰', '残' => '殘', '欺' => '欺',
        '挤' => '擠', '恐' => '恐', '惊' => '驚', '骇' => '駭', '坏' => '壞',
        '旧' => '舊', '销' => '銷', '额' => '額', '乱' => '亂', '凶' => '兇',
        '务' => '務', '导' => '導', '恶' => '惡', '况' => '況', '为' => '為',
        '状' => '狀', '稳' => '穩', '络' => '絡', '联' => '聯', '夸' => '誇',
        '误' => '誤', '咨' => '諮', '负' => '負', '辅' => '輔', '板' => '闆',
        '电' => '電', '头' => '頭', '题' => '題', '实' => '實', '际' => '際',
        '药' => '藥', '总' => '總', '间' => '間', '长' => '長', '话' => '話',
    ];

    /**
     * L3 handoff triggers: billing disputes, refunds/termination, complaints,
     * and student physical/mental wellbeing & safety.
     *
     * @var array<string, string> label => regex
     */
    private const HANDOFF_RULES = [
        // Billing disputes
        '算錯' => '/算錯/u',
        '扣錯' => '/扣錯/u',
        '多扣' => '/多扣/u',
        '重複扣' => '/重複扣/u',
        '重複收' => '/重複收/u',
        '多收' => '/多收/u',
        '收錯' => '/收錯/u',
        '金額不對' => '/金額(?:不對|有誤|怪怪|錯)/u',
        '帳單不對' => '/帳(?:單|目)?(?:不對|有誤|有問題|怪怪|錯)/u',
        '對帳有問題' => '/對帳有問題/u',
        '亂扣' => '/亂扣/u',
        '亂收' => '/亂收/u',
        '收費爭議' => '/(?:收費|帳務|費用|金額)爭議/u',
        '為什麼扣' => '/為什麼(?:被)?扣/u',
        '怎麼又扣' => '/怎麼(?:又|一直|還)扣/u',
        // Refunds & termination
        '退費' => '/退費/u',
        '退款' => '/退款/u',
        '退錢' => '/退錢/u',
        '退學費' => '/退學費/u',
        '退堂' => '/退堂/u',
        '退班' => '/退班/u',
        '解約' => '/解約/u',
        '停補' => '/停補|不補了|不上了/u',
        // Complaints & human escalation
        '客訴' => '/客訴/u',
        '投訴' => '/投訴/u',
        '申訴' => '/申訴/u',
        '抱怨' => '/抱怨/u',
        '太誇張' => '/太誇張|太扯|太離譜|很離譜/u',
        '很不滿' => '/(?:非常|很|超)不滿|很生氣|氣死/u',
        '態度差' => '/態度(?:很差|不好|太差|差|惡劣)/u',
        '不專業' => '/不專業/u',
        '找主任' => '/找主任|找主管|找老闆|主任回電|主任聯絡/u',
        '消保官' => '/消保官|檢舉|給負評|留負評/u',
        '換老師' => '/換老師/u',
        '老師太兇' => '/(?:老師)?(?:太兇|很兇|罵小孩|打小孩|兇小孩)/u',
        // Student physical & mental wellbeing / safety
        '發燒' => '/發燒|高燒|燒到/u',
        '急診' => '/急診/u',
        '住院' => '/住院/u',
        '看醫生' => '/看醫生|看醫師|看診|去醫院|送醫院|醫院檢查/u',
        '受傷' => '/受傷|流血|瘀青|摔傷|扭傷|骨折/u',
        '跌倒' => '/跌倒|撞到頭/u',
        '過敏' => '/過敏|氣喘|昏倒|抽搐|嘔吐|腸胃炎|確診/u',
        '霸凌' => '/霸凌|被欺負|被同學打|被打|排擠/u',
        '身心狀況' => '/身心|心理(?:輔導|諮商|狀況)|憂鬱|焦慮|恐慌|崩潰|自傷|自殘|失眠/u',
        '情緒不穩' => '/情緒(?:不穩|低落|崩潰|不好)|壓力(?:太大|很大)|哭不停|一直在哭|不敢去上課|拒學|怕老師/u',
    ];

    /**
     * Strong (unambiguous) patterns per non-other intent.
     *
     * @var array<string, array<string, string>> intent => [label => regex]
     */
    private const STRONG_RULES = [
        self::INTENT_SCHEDULE => [
            '課表' => '/課表|課錶|可表/u',
            '上課時間' => '/上課(?:的)?時間/u',
            '幾點上課' => '/(?:幾點|幾典|ㄐㄧˇ點)(?:要)?上(?:課|可)/u',
            '幾點下課' => '/(?:幾點|ㄐㄧˇ點)下課/u',
            '星期幾上課' => '/(?:星期幾|禮拜幾|週幾|哪幾天|哪天)(?:要)?上課/u',
            '排課' => '/排課|排了哪(?:幾)?天/u',
            '有課嗎' => '/(?:有沒有|有沒|有|要上)課(?:嗎|ㄇ|ㄚ|ㄋ|\?|$)/u',
            '有ㄎㄜˋ' => '/有ㄎㄜˋ|上ㄎㄜˋ/u',
            '今天有課' => '/(?:今天|明天|後天|這週|本週|下週|禮拜[一二三四五六日天]|星期[一二三四五六日天]|週[一二三四五六日天])(?:晚上|下午|早上)?(?:有沒|有沒有|要)?(?:有課|上課嗎|上課ㄇ|上什麼課|上啥課)/u',
            '上什麼課' => '/上(?:什麼|啥)課/u',
            '幾點課' => '/(?:幾點|ㄐㄧˇ點)的?課/u',
        ],
        self::INTENT_ATTENDANCE => [
            '出席' => '/出缺席|(?<!無法)(?<!不能)(?<!不克)(?<!辦法)出席|出習|缺席/u',
            '到班' => '/到班|ㄉㄠˋ班|安全到達/u',
            '到了嗎' => '/(?:已經)?到了(?:嗎|沒|沒有|ㄇ|ㄌㄇ)/u',
            '有到' => '/(?:有沒有|有沒|有)到(?:嗎|沒|ㄇ|班|教室|了|\?|$)/u',
            '有去上課' => '/(?:有沒有|有沒|有)去(?:上課)?(?:嗎|沒|ㄇ|\?|$)/u',
            '進教室' => '/進教室|在教室(?:了)?(?:嗎|沒|ㄇ)/u',
            '簽到' => '/簽到|簽道|簽退|打卡|刷卡|點名/u',
            '下課了嗎' => '/下課(?:了)?(?:嗎|沒|沒有|ㄇ|ㄌㄇ)/u',
            '離開了嗎' => '/離開(?:了)?(?:嗎|沒|ㄇ)|走了(?:嗎|沒|ㄇ)/u',
            '遲到' => '/遲到|池到|早退/u',
            '上課紀錄' => '/上課紀錄|缺課紀錄/u',
        ],
        self::INTENT_BALANCE => [
            '堂數' => '/堂數|糖數|堂樹/u',
            '餘堂' => '/餘堂|剩餘堂|剩堂/u',
            '剩幾堂' => '/(?:還)?剩(?:下)?(?:幾|ㄐㄧˇ|多少)(?:堂|節|次|糖)/u',
            '還有幾堂' => '/還有(?:幾|ㄐㄧˇ|多少)(?:堂|節|次|糖)/u',
            '上了幾堂' => '/(?:已|已經)?上(?:了)?(?:幾|ㄐㄧˇ)(?:堂|節)/u',
            '扣了幾堂' => '/(?:已|已經)?扣(?:了)?(?:幾|ㄐㄧˇ)堂/u',
            '用了幾堂' => '/(?:已|已經)?用(?:了)?(?:幾|ㄐㄧˇ)(?:堂|節)/u',
            '剩幾小時' => '/(?:還)?剩(?:幾|多少)小時|時數(?:還)?剩/u',
            '方案剩' => '/方案(?:還)?剩/u',
        ],
        self::INTENT_UNPAID => [
            '未繳' => '/未繳|沒繳|還沒繳|尚未繳|未交(?:費|學費|錢|款)|沒交費/u',
            '繳費' => '/繳費|交費|ㄐㄧㄠˇ費|繳款|繳費單|催繳/u',
            '繳了嗎' => '/(?:有|已經)?繳(?:過)?(?:了)?(?:嗎|沒|沒有|ㄇ|ㄌㄇ)/u',
            '學費' => '/學費|學菲|學廢|補習費|月費/u',
            '欠費' => '/欠費|欠繳|尾款/u',
            '帳單' => '/帳單/u',
            '多少錢' => '/(?:要繳|這期|下期|費用|總共)?(?:多少錢|ㄉㄨㄛ少錢|繳多少|要繳多少)/u',
            '匯款' => '/匯款|轉帳|轉賬|匯了|入帳|匯款帳號|轉帳帳號/u',
            '收據' => '/收據|發票|對帳/u',
            '這期費用' => '/(?:這期|下期|本期|上期)(?:的)?(?:費用|多少)/u',
        ],
        self::INTENT_LEAVE => [
            '請假' => '/請假|請價|請家|清假|晴假|請ㄐㄧㄚˋ|請(?:一|半|兩|二|三|\d+)(?:天|堂|節)假/u',
            '假別' => '/事假|病假|公假|告假|銷假/u',
            '不能上課' => '/(?:沒辦法|無法|不能|沒空|ㄅㄨˋ能|ㄇㄟˊ辦法)(?:去)?(?:上課|出席)/u',
            '不克出席' => '/不克出席|不克前往/u',
            '不去上課' => '/(?:今天|明天|這週|下週|禮拜[一二三四五六日天]|星期[一二三四五六日天])?(?:不|不會)去上課/u',
            '今天不去' => '/(?:今天|明天|晚上|下午)(?:先)?不去(?:了)?(?:ㄛ|喔|哦|!|\.|$)/u',
        ],
        self::INTENT_MAKEUP => [
            '補課' => '/補課|補可|部課|捕課|補ㄎㄜˋ/u',
            '補堂' => '/補堂|補回(?:來)?/u',
            '補那堂' => '/補(?:上週|這週|上次|之前|那堂|這堂|一堂|兩堂)/u',
            '調課' => '/調課|條課|ㄊㄧㄠˊ課|改課/u',
            '改期' => '/改期|改(?:上課)?時間|調(?:上課)?時間|換(?:上課)?時段|改時段|調時段/u',
        ],
    ];

    /**
     * Weak / ambiguous patterns: a hit here alone yields `confidence: 'low'`.
     *
     * @var array<string, array<string, string>> intent => [label => regex]
     */
    private const WEAK_RULES = [
        self::INTENT_SCHEDULE => [
            '時間表' => '/時間表|時刻表|行程表/u',
            '明天幾點' => '/(?:今天|明天|這週|下週|禮拜[一二三四五六日天]|星期[一二三四五六日天])幾點/u',
        ],
        self::INTENT_ATTENDANCE => [
            '去了嗎' => '/去了(?:嗎|沒|ㄇ)|到沒/u',
            '出來了嗎' => '/(?:進去|出來)(?:了)?(?:嗎|沒|ㄇ)/u',
        ],
        self::INTENT_BALANCE => [
            '幾堂課' => '/幾堂課/u',
            '剩多少' => '/(?:還)?剩多少|還有多少/u',
        ],
        self::INTENT_UNPAID => [
            '費用' => '/費用|收費|付費|付款/u',
            '付了嗎' => '/付(?:了)?(?:嗎|沒|ㄇ)|要付多少/u',
        ],
        self::INTENT_LEAVE => [
            '家裡有事' => '/(?:家裡|臨時)有事/u',
            '沒辦法去' => '/(?:沒辦法|不能)去/u',
        ],
        self::INTENT_MAKEUP => [
            '補一下' => '/補一下/u',
            '改別天' => '/改(?:別天|天上)|換一天|挪到|延到/u',
        ],
    ];

    /**
     * Classify a parent LINE message into one intent with confidence and matched tags.
     *
     * @return array{intent: string, confidence: 'high'|'low', matched: list<string>}
     */
    public static function classify(string $text): array
    {
        $normalized = self::normalize($text);
        if ($normalized === '') {
            return [
                'intent' => self::INTENT_OTHER,
                'confidence' => self::CONFIDENCE_LOW,
                'matched' => [],
            ];
        }

        // L3 risk tiering: disputes, refunds, complaints, and student wellbeing ALWAYS hand off.
        $handoffHits = self::matchRuleSet($normalized, self::HANDOFF_RULES);
        if ($handoffHits !== []) {
            return [
                'intent' => self::INTENT_OTHER,
                'confidence' => self::CONFIDENCE_HIGH,
                'matched' => array_values(array_unique(array_merge([self::HANDOFF_TAG], $handoffHits))),
            ];
        }

        /** @var array<string, array{strong: list<string>, weak: list<string>}> $hits */
        $hits = [];
        foreach (self::STRONG_RULES as $intent => $rules) {
            $strong = self::matchRuleSet($normalized, $rules);
            $weak = self::matchRuleSet($normalized, self::WEAK_RULES[$intent]);
            if ($strong !== [] || $weak !== []) {
                $hits[$intent] = ['strong' => $strong, 'weak' => $weak];
            }
        }

        if ($hits === []) {
            return [
                'intent' => self::INTENT_OTHER,
                'confidence' => self::CONFIDENCE_LOW,
                'matched' => [],
            ];
        }

        $ranked = array_keys($hits);
        usort($ranked, static function (string $a, string $b) use ($hits): int {
            $strongCmp = count($hits[$b]['strong']) <=> count($hits[$a]['strong']);
            if ($strongCmp !== 0) {
                return $strongCmp;
            }
            $weakCmp = count($hits[$b]['weak']) <=> count($hits[$a]['weak']);
            if ($weakCmp !== 0) {
                return $weakCmp;
            }

            return self::INTENT_PRIORITY[$a] <=> self::INTENT_PRIORITY[$b];
        });

        $topIntent = $ranked[0];
        $allMatched = [];
        foreach ($ranked as $intent) {
            foreach ($hits[$intent]['strong'] as $label) {
                $allMatched[] = $label;
            }
            foreach ($hits[$intent]['weak'] as $label) {
                $allMatched[] = $label;
            }
        }

        $multipleIntents = count($hits) > 1;
        $onlyWeak = $hits[$topIntent]['strong'] === [];
        $confidence = ($multipleIntents || $onlyWeak) ? self::CONFIDENCE_LOW : self::CONFIDENCE_HIGH;

        return [
            'intent' => $topIntent,
            'confidence' => $confidence,
            'matched' => array_values(array_unique($allMatched)),
        ];
    }

    /**
     * Every subject a sentence touches with the words that matched, for finding what may still be open (#6797).
     * classify() names one subject and stops at a complaint or an illness, so 「發燒要請假」 would not read as a leave there.
     *
     * @return array<string, list<string>> intent => matched labels
     */
    public static function topics(string $text): array
    {
        $normalized = self::normalize($text);
        $topics = [];
        foreach (self::STRONG_RULES as $intent => $rules) {
            $hits = self::matchRuleSet($normalized, $rules + self::WEAK_RULES[$intent]);
            if ($hits !== []) {
                $topics[$intent] = $hits;
            }
        }

        return $topics;
    }

    /**
     * Nobody can tell what is asked: the director answers without a draft, and headquarters sees only a fixed
     * topic and how many, never the sentence.
     *
     * @param array{intent: string, confidence: string, matched: list<string>} $read
     */
    public static function unclear(array $read): bool
    {
        return $read['intent'] === self::INTENT_OTHER || $read['confidence'] !== self::CONFIDENCE_HIGH;
    }

    private static function normalize(string $text): string
    {
        // Normalize full-width spaces/punctuation to half-width, collapse whitespace, lowercase ASCII.
        $s = str_replace(["\u{3000}", "\r", "\n", "\t"], ' ', $text);
        $s = str_replace(['？', '！', '，', '。', '（', '）'], ['?', '!', ',', '.', '(', ')'], $s);
        $s = preg_replace('/\s+/u', ' ', trim($s)) ?? '';
        if ($s === '') {
            return '';
        }
        $s = mb_strtolower($s, 'UTF-8');

        return strtr($s, self::SIMPLIFIED_TO_TRADITIONAL);
    }

    /**
     * @param  array<string, string>  $rules
     * @return list<string>
     */
    private static function matchRuleSet(string $text, array $rules): array
    {
        $matched = [];
        foreach ($rules as $label => $pattern) {
            if (preg_match($pattern, $text) === 1) {
                $matched[] = $label;
            }
        }

        return $matched;
    }
}
