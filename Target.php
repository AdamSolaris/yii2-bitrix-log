<?php

namespace AdamSolaris\bitrixlog;

use yii\base\InvalidValueException;
use yii\di\Instance;
use yii\helpers\VarDumper;
use yii\httpclient\Client;
use yii\log\Logger;

class Target extends \yii\log\Target
{
    /**
     * @var int maximum length of a message.
     */
    const MAX_MESSAGE_LENGTH = 5000;

    /**
     * @var bool whether to split long messages into multiple ones.
     */
    public $splitLongMessages = true;

    /**
     * @var Client|array|string Yii HTTP client configuration.
     * This can be a component ID, a configuration array or a Client instance.
     */
    public $httpClient = [
        'class' => 'yii\httpclient\Client',
    ];

    /**
     * @var string bitrix address
     */
    public $address;

    /**
     * @var string bitrix user id
     */
    public $userId;

    /**
     * @var string bitrix webhook
     */
    public $webhook;

    /**
     * @var string bitrix dialog id
     */
    public $dialogId;

    /**
     * @var string log message template.
     */
    public $template = '{levelAndRequest}

{text}

{category}
{user}
{stackTrace}';

    /**
     * @var array log message template substitutions.
     * [[defaultSubstitutions()]] will be used by default.
     */
    public $substitutions;

    /**
     * @var string[] level emoji per a logger level.
     */
    public $levelEmojis = [
        Logger::LEVEL_ERROR => '☠️',
        Logger::LEVEL_WARNING => '⚠️',
        Logger::LEVEL_INFO => 'ℹ️',
        Logger::LEVEL_TRACE => '📝',
    ];

    /**
     * @inheritDoc
     */
    public function __construct($config = [])
    {
        $this->exportInterval = 1;
        parent::__construct($config);
    }

    /**
     * @inheritDoc
     */
    public function init()
    {
        parent::init();
        $this->httpClient = Instance::ensure($this->httpClient, Client::className());
        if ($this->substitutions === null) {
            $this->substitutions = $this->defaultSubstitutions();
        }
    }

    /**
     * @inheritDoc
     * @throws \yii\base\InvalidValueException
     */
    public function export()
    {
        foreach ($this->messages as $message) {
            $formattedMessage = $this->formatMessageText($message);
            if ($formattedMessage === null) {
                continue;
            }

            foreach ($this->handleMessageLength($formattedMessage) as $chunk) {
                $request = [
                    'DIALOG_ID' => $this->dialogId,
                    'MESSAGE' => $chunk,
                ];

                $response = $this->httpClient
                    ->post(sprintf('https://%s/rest/%s/%s/im.message.add.json', $this->address, $this->userId, $this->webhook), $request)
                    ->setFormat(Client::FORMAT_JSON)
                    ->send();

                if (!$response->getIsOk()) {
                    if (isset($response->getData()['result'])) {
                        $description = $response->getData()['result'];
                    } else {
                        $description = $response->getContent();
                    }
                    throw new InvalidValueException(
                        'Unable to send logs to Bitrix: ' . $description, (int) $response->getStatusCode()
                    );
                }
            }
        }
    }

    /**
     * Returns a formatted message text.
     * @param array $message raw message.
     * @return string|null formatted message text.
     */
    protected function formatMessageText($message)
    {
        if (is_string($message[0]) && strpos($message[0], '$_GET = [') === 0) {
            return null;
        }

        return preg_replace_callback('/{([^}]+)}([\n]*|$)/', function (array $matches) use ($message) {
            if (isset($this->substitutions[$matches[1]])) {
                $value = $this->substitute($matches[1], $message);
                if ($value !== '') {
                    return $value . $matches[2];
                }
            }
            return '';
        }, $this->template);
    }

    /**
     * Handles message length by truncating or splitting it.
     * @param string $message
     * @return string[]
     */
    private function handleMessageLength(string $message): array
    {
        $truncatedMarker = ' (...truncated)';
        if (!$this->splitLongMessages && mb_strlen($message) > self::MAX_MESSAGE_LENGTH) {
            return [mb_substr($message, 0, self::MAX_MESSAGE_LENGTH - mb_strlen($truncatedMarker)) . $truncatedMarker];
        }

        return str_split($message, self::MAX_MESSAGE_LENGTH);
    }

    /**
     * Returns a `sendMessage` request for Bitrix.
     * @param array $message raw message.
     * @return array|null request as an array.
     * @deprecated use formatMessageText() instead.
     */
    protected function formatMessageRequest($message)
    {
        $text = $this->formatMessageText($message);
        if ($text === null) {
            return null;
        }

        return [
            'DIALOG_ID' => $this->dialogId,
            'MESSAGE' => $text,
        ];
    }

    /**
     * Returns an array with the default substitutions.
     * @return array default substitutions.
     */
    protected function defaultSubstitutions()
    {
        return [
            'levelAndRequest' => [
                'title' => null,
                'short' => false,
                'wrapAsCode' => false,
                'value' => function (array $message) {
                    $level = Logger::getLevelName($message[1]);
                    if (isset($this->levelEmojis[$message[1]])) {
                        $value = $this->levelEmojis[$message[1]] . ' ';
                    } else {
                        $value = '[' . ucfirst($level) . '] ';
                    }

                    if (\Yii::$app !== null && !\Yii::$app->request->getIsConsoleRequest()) {
                        $value .= \Yii::$app->request->getAbsoluteUrl();
                    } elseif (isset($_SERVER['argv'])) {
                        $value .= '`' . implode(' ', $_SERVER['argv']) . '`';
                    }

                    return $value;
                },
            ],
            'category' => [
                'emojiTitle' => '📖',
                'short' => true,
                'wrapAsCode' => false,
                'value' => function (array $message) {
                    return $message[2];
                },
            ],
            'user' => [
                'emojiTitle' => '🙂',
                'short' => true,
                'wrapAsCode' => false,
                'value' => function (array $message) {
                    $value = [];
                    if (\Yii::$app !== null && !\Yii::$app->request->getIsConsoleRequest()) {
                        $ip = \Yii::$app->request->getUserIP();
                        if ((string) $ip !== '') {
                            $value[] = $ip;
                        }
                    }

                    if (\Yii::$app !== null && \Yii::$app->has('user', true) && \Yii::$app->user->getIdentity(false)) {
                        $id = \Yii::$app->user->id;
                        if ((string) $id !== '') {
                            $value[] = "ID: {$id}";
                        }
                    }

                    return implode(str_repeat(' ', 4), $value);
                },
            ],
            'stackTrace' => [
                'title' => 'Stack Trace',
                'short' => false,
                'wrapAsCode' => true,
                'value' => function (array $message) {
                    if (!isset($message[4]) || empty($message[4])) {
                        return '';
                    }

                    $traces = array_map(function ($trace) {
                        return "in {$trace['file']}:{$trace['line']}";
                    }, $message[4]);

                    return implode("\n", $traces);
                },
            ],
            'text' => [
                'title' => null,
                'short' => false,
                'wrapAsCode' => true,
                'value' => function (array $message) {
                    $text = $message[0];
                    if (!is_string($text)) {
                        if ($text instanceof \Throwable || $text instanceof \Exception) {
                            $text = (string) $text;
                        } else {
                            $text = VarDumper::export($text);
                        }
                    }
                    return $text;
                },
            ],
        ];
    }

    /**
     * Returns a substituted value.
     * @param string $name
     * @param array $message
     * @return string
     */
    private function substitute($name, array $message)
    {
        $config = $this->substitutions[$name];
        $value = (string) call_user_func($config['value'], $message);
        if ($value === '') {
            return '';
        }

        if ($config['wrapAsCode']) {
            if ($config['short']) {
                $value = '`' . $value . '`';
            } else {
                $value = "[code]\n" . $value . "\n[/code]";
            }
        }

        if (isset($config['title'])) {
            $separator = $config['short'] ? ' ' : "\n";
            $value = "[b]{$config['title']}[/b]:{$separator}{$value}";
        } elseif (isset($config['emojiTitle'])) {
            $value = "{$config['emojiTitle']} {$value}";
        }

        return $value;
    }
}
