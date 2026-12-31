#include "PagerClient.h"

#include <QJsonArray>
#include <QJsonDocument>
#include <QNetworkRequest>
#include <QRegularExpression>
#include <QUuid>
#include <QUrl>

#include <algorithm>

#if defined(Q_OS_ANDROID)
#include <QJniObject>
#endif

namespace {
bool validMessageId(const QString &id)
{
    static const QRegularExpression pattern(
        QStringLiteral("^[1-9][0-9]{0,19}$"));
    bool ok = false;
    const auto value = id.toULongLong(&ok);
    const auto match = pattern.match(id);
    return ok && value > 0 && match.hasMatch() &&
           match.capturedLength() == id.size();
}
}

PagerClient::PagerClient(QObject *parent)
    : QObject(parent)
{
    m_timer.setInterval(10000);

    connect(&m_timer, &QTimer::timeout, this, [this]() {
        if (m_token.isEmpty())
            reloadCredential();

        if (!m_verified)
            enqueue({{"action", "options"}});
        else
            scheduleSync();
    });

    m_timer.start();
}

PagerClient::~PagerClient()
{
    stop();
}

void PagerClient::stop()
{
    m_timer.stop();
    cancelRequests();
    m_token.clear();
}

int PagerClient::unreadCount() const
{
    int count = 0;

    for (const auto &value : m_inbox) {
        if (value.toMap().value("acknowledged_at").isNull())
            ++count;
    }

    return count;
}

int PagerClient::pendingAcknowledgementCount() const
{
    int count = 0;
    for (const auto &value : m_inbox) {
        const auto message = value.toMap();
        if (message.value("require_ack").toBool() &&
            message.value("acknowledged_at").isNull())
            ++count;
    }
    return count;
}

void PagerClient::setStatus(const QString &status)
{
    if (m_status == status)
        return;

    m_status = status;
    emit statusChanged();
}

void PagerClient::setSendBusy(bool busy)
{
    if (m_sendBusy == busy)
        return;

    m_sendBusy = busy;
    emit sendBusyChanged();
}

void PagerClient::cancelRequests()
{
    m_queue.clear();
    m_current = {};

    if (m_reply) {
        auto *reply = m_reply;
        m_reply = nullptr;

        QObject::disconnect(reply, nullptr, this, nullptr);
        reply->abort();
        reply->deleteLater();
    }
}

void PagerClient::resetState()
{
    m_verified = false;
    cancelRequests();

    m_inbox.clear();
    m_outbox.clear();
    clearRecipientStatuses();
    m_sendTgs.clear();
    m_forwardBridges.clear();
    m_receiveTgs.clear();
    m_onlineUsers.clear();
    m_seen.clear();

    m_pendingFingerprint.clear();
    m_pendingRequestId.clear();

    setSendBusy(false);

    emit inboxChanged();
    emit outboxChanged();
    emit optionsChanged();
    emit onlineUsersChanged();
}

QByteArray PagerClient::loadCredential() const
{
#if defined(Q_OS_ANDROID)
    if (m_profile.isEmpty())
        return {};

    const QJniObject context = QJniObject::callStaticObjectMethod(
        "org/qtproject/qt/android/QtNative",
        "getContext",
        "()Landroid/content/Context;");

    if (!context.isValid())
        return {};

    const QJniObject call = QJniObject::fromString(m_profile);

    const QJniObject token = QJniObject::callStaticObjectMethod(
        "yo6say/latry/LatryPortalTokenStore",
        "loadTokenForCallsign",
        "(Landroid/content/Context;Ljava/lang/String;)"
        "Ljava/lang/String;",
        context.object(),
        call.object<jstring>());

    return token.toString().trimmed().toUtf8();
#else
    return {};
#endif
}

void PagerClient::setProfileCallsign(const QString &callsign)
{
    const QString normalized = callsign.trimmed().toUpper();

    if (m_profile == normalized)
        return;

    m_token.clear();
    m_profile = normalized;
    resetState();
    setStatus(tr("Portal login required"));

    emit profileChanged();

    reloadCredential();
}

void PagerClient::reloadCredential()
{
    const QByteArray token = loadCredential();

    if (token == m_token)
        return;

    m_token.clear();
    resetState();
    m_token = token;

    if (m_token.isEmpty()) {
        setStatus(tr("Portal login required"));
        return;
    }

    setStatus(tr("Connecting to Pager..."));

    refresh();
}

void PagerClient::setActiveTalkgroup(int tg)
{
    tg = std::max(0, tg);

    if (m_activeTg == tg)
        return;

    m_activeTg = tg;
    emit activeTalkgroupChanged();

    scheduleSync();
}

bool PagerClient::enqueue(const QJsonObject &job, bool priority)
{
    if (m_token.isEmpty())
        return false;

    if (!m_verified && job.value("action").toString() != "options")
        return false;

    if (m_current == job || m_queue.contains(job))
        return true;

    if (m_queue.size() >= 128)
        return false;

    if (priority)
        m_queue.prepend(job);
    else
        m_queue.enqueue(job);

    pump();
    return true;
}

void PagerClient::scheduleSync(bool priority)
{
    if (m_token.isEmpty())
        return;

    int tg = 0;

    for (const auto &value : m_receiveTgs) {
        if (value.toInt() == m_activeTg) {
            tg = m_activeTg;
            break;
        }
    }

    for (qsizetype i = m_queue.size(); i > 0; --i) {
        if (m_queue.at(i - 1).value("action").toString() == "sync")
            m_queue.removeAt(i - 1);
    }

    enqueue({
        {"action", "sync"},
        {"tg", tg}
    }, priority);
}

void PagerClient::raiseAlarm(
    const QString &sender,
    bool sound, bool vibration, bool notification)
{
#if defined(Q_OS_ANDROID)
    const QJniObject context =
        QJniObject::callStaticObjectMethod(
            "org/qtproject/qt/android/QtNative",
            "getContext",
            "()Landroid/content/Context;");

    if (!context.isValid())
        return;

    QJniObject::callStaticMethod<void>(
        "yo6say/latry/LatryActivity",
        "playPagerAlarm",
        "(Landroid/content/Context;ZZ)V",
        context.object(),
        static_cast<jboolean>(sound),
        static_cast<jboolean>(vibration));

    if (notification) {
        const auto call = QJniObject::fromString(sender);

        QJniObject::callStaticMethod<void>(
            "yo6say/latry/LatryActivity",
            "postPagerNotification",
            "(Landroid/content/Context;Ljava/lang/String;)V",
            context.object(),
            call.object<jstring>());
    }
#else
    Q_UNUSED(sender);
    Q_UNUSED(sound);
    Q_UNUSED(vibration);
    Q_UNUSED(notification);
#endif
}

void PagerClient::flashAlarm()
{
#if defined(Q_OS_ANDROID)
    const QJniObject context =
        QJniObject::callStaticObjectMethod(
            "org/qtproject/qt/android/QtNative",
            "getContext",
            "()Landroid/content/Context;");

    if (context.isValid()) {
        QJniObject::callStaticMethod<void>(
            "yo6say/latry/LatryActivity",
            "flashPagerAlarm",
            "(Landroid/content/Context;)V",
            context.object());
    }
#endif
}

void PagerClient::silenceAlarm()
{
#if defined(Q_OS_ANDROID)
    const QJniObject context =
        QJniObject::callStaticObjectMethod(
            "org/qtproject/qt/android/QtNative",
            "getContext",
            "()Landroid/content/Context;");

    if (context.isValid()) {
        QJniObject::callStaticMethod<void>(
            "yo6say/latry/LatryActivity",
            "silencePagerAlarm",
            "(Landroid/content/Context;)V",
            context.object());
    }
#endif
}

void PagerClient::syncNow()
{
    reloadCredential();

    if (m_token.isEmpty())
        return;

    if (m_verified)
        scheduleSync(true);
    else
        enqueue({{"action", "options"}}, true);
}

void PagerClient::refresh()
{
    enqueue({{"action", "options"}});
    enqueue({{"action", "inbox"}});
    enqueue({{"action", "outbox"}});

    scheduleSync();
}

void PagerClient::refreshHistory()
{
    enqueue({{"action", "inbox"}});
    enqueue({{"action", "outbox"}});

    if (!m_recipientStatusMessageId.isEmpty())
        refreshRecipientStatuses(m_recipientStatusMessageId);
}

void PagerClient::refreshOnline(int tg)
{
    if (tg != m_onlineTg) {
        m_onlineTg = tg;
        m_onlineUsers.clear();
        emit onlineUsersChanged();
    }

    if (tg > 0) {
        enqueue({
            {"action", "online"},
            {"tg", tg}
        });
    }
}

bool PagerClient::sendMessage(
    int tg,
    const QString &mode,
    const QString &recipients,
    const QString &message)
{
    return sendMessageWithOptions(
        tg, mode, recipients, message, true, false, QString());
}

bool PagerClient::sendMessageWithOptions(
    int tg,
    const QString &mode,
    const QString &recipients,
    const QString &message,
    bool requireDeliveryReceipt,
    bool requireAck,
    const QString &replyToMessageId)
{
    return sendMessageWithBridgeOptions(
        tg, mode, recipients, message,
        requireDeliveryReceipt, requireAck, replyToMessageId, false);
}

bool PagerClient::sendMessageWithBridgeOptions(
    int tg,
    const QString &mode,
    const QString &recipients,
    const QString &message,
    bool requireDeliveryReceipt,
    bool requireAck,
    const QString &replyToMessageId,
    bool forwardToBridge)
{
    if (m_sendBusy || m_token.isEmpty() || !m_verified)
        return false;

    if (tg <= 0 ||
        message.trimmed().isEmpty() ||
        message.size() > 240) {

        setStatus(tr("Invalid Pager message"));
        return false;
    }

    if (!replyToMessageId.isEmpty() &&
        (!validMessageId(replyToMessageId) || mode != "individual")) {
        setStatus(tr("Invalid reply reference"));
        return false;
    }

    if (forwardToBridge) {
        const bool available = std::any_of(
            m_forwardBridges.cbegin(), m_forwardBridges.cend(),
            [tg](const QVariant &route) {
                return route.toMap().value("tg").toInt() == tg;
            });

        if (!available || mode != "cq" || !replyToMessageId.isEmpty()) {
            setStatus(tr("FRN forwarding unavailable"));
            return false;
        }
    }

    QStringList targets;

    if (mode != "cq") {
        targets = recipients.toUpper().split(
            QRegularExpression("[,;\\s]+"),
            Qt::SkipEmptyParts);

        targets.removeDuplicates();
        targets.sort();
    }

    QJsonObject job {
        {"action", "send"},
        {"tg", tg},
        {"mode", mode},
        {"message", message.trimmed()},
        {"require_delivery_receipt", requireDeliveryReceipt},
        {"require_ack", requireAck},
        {"forward_to_bridge", forwardToBridge},
        {"recipients", QJsonArray::fromStringList(targets)}
    };

    if (!replyToMessageId.isEmpty())
        job.insert("reply_to_message_id", replyToMessageId);

    const QByteArray fingerprint =
        QJsonDocument(job).toJson(QJsonDocument::Compact);

    if (m_pendingFingerprint != fingerprint) {
        m_pendingFingerprint = fingerprint;
        m_pendingRequestId =
            QUuid::createUuid().toString(QUuid::WithoutBraces);
    }

    job.insert("request_id", m_pendingRequestId);

    setSendBusy(true);
    setStatus(tr("Sending..."));

    if (!enqueue(job, true)) {
        setSendBusy(false);
        setStatus(tr("Pager queue is busy"));
        return false;
    }

    return true;
}

void PagerClient::clearRecipientStatuses()
{
    for (qsizetype i = m_queue.size(); i > 0; --i) {
        if (m_queue.at(i - 1).value("action").toString() == "recipient_status")
            m_queue.removeAt(i - 1);
    }

    m_recipientStatusMessageId.clear();
    m_recipientStatuses.clear();
    m_recipientStatusError.clear();
    m_recipientStatusBusy = false;
    emit recipientStatusesChanged();
}

void PagerClient::refreshRecipientStatuses(const QString &messageId)
{
    const QString id = messageId;
    if (!validMessageId(id)) {
        clearRecipientStatuses();
        setStatus(tr("Invalid message ID"));
        return;
    }

    if (m_recipientStatusMessageId != id) {
        for (qsizetype i = m_queue.size(); i > 0; --i) {
            if (m_queue.at(i - 1).value("action").toString() == "recipient_status")
                m_queue.removeAt(i - 1);
        }

        m_recipientStatuses.clear();
        m_recipientStatusMessageId = id;
    }

    m_recipientStatusBusy = true;
    m_recipientStatusError.clear();
    emit recipientStatusesChanged();

    if (m_recipientStatusMessageId != id)
        return;

    if (!enqueue({
        {"action", "recipient_status"},
        {"message_id", id}
    })) {
        m_recipientStatuses.clear();
        m_recipientStatusBusy = false;
        m_recipientStatusError = tr("Pager unavailable or queue busy");
        emit recipientStatusesChanged();
    }
}

void PagerClient::acknowledge(const QString &messageId)
{
    enqueue({
        {"action", "ack"},
        {"message_id", messageId},
        {"status", "acknowledged"}
    }, true);
}

void PagerClient::pump()
{
    if (m_reply || m_queue.isEmpty() || m_token.isEmpty())
        return;

    const QJsonObject job = m_queue.dequeue();
    m_current = job;

    QNetworkRequest request(QUrl(QStringLiteral(
        "https://svxportal.pmr446.si/latry_pager_stage_api.php"
    )));

    request.setHeader(
        QNetworkRequest::ContentTypeHeader,
        "application/json");

    request.setRawHeader("Accept", "application/json");

    request.setRawHeader(
        "Authorization",
        QByteArray("Bearer ") + m_token);

    request.setAttribute(
        QNetworkRequest::RedirectPolicyAttribute,
        int(QNetworkRequest::ManualRedirectPolicy));

    request.setTransferTimeout(8000);

    auto *reply = m_network.post(
        request,
        QJsonDocument(job).toJson(QJsonDocument::Compact));

    m_reply = reply;

    connect(reply, &QNetworkReply::finished, this,
        [this, reply, job]() {

        if (m_reply != reply)
            return;

        m_reply = nullptr;
        m_current = {};

        const int http = reply->attribute(
            QNetworkRequest::HttpStatusCodeAttribute).toInt();

        const QByteArray bytes = reply->readAll();

        const QJsonObject result =
            QJsonDocument::fromJson(bytes).object();

        const bool ok =
            reply->error() == QNetworkReply::NoError &&
            result.value("ok").toBool();

        const QString action = job.value("action").toString();

        reply->deleteLater();

        if (http == 401) {
            m_token.clear();
            resetState();
            setStatus(tr("Portal login required"));

            if (action == "send")
                emit sendFinished(false);

            return;
        }

        if (ok) {
            applyResult(job, result);

        } else {
            QString error = result.value("error").toString();

            if (error.isEmpty())
                error = tr("Pager connection failed (%1)").arg(http);

            if (action == "recipient_status") {
                if (job.value("message_id").toString() ==
                    m_recipientStatusMessageId) {
                    m_recipientStatuses.clear();
                    m_recipientStatusBusy = false;
                    m_recipientStatusError = error;
                    emit recipientStatusesChanged();
                }
            } else {
                setStatus(error);
            }

            if (action == "send") {
                setSendBusy(false);
                emit sendFinished(false);
            }
        }

        pump();
    });
}

void PagerClient::applyResult(
    const QJsonObject &job,
    const QJsonObject &result)
{
    const QString action = job.value("action").toString();

    if (action == "options") {
        const QString verifiedCallsign =
            result.value("callsign").toString().trimmed().toUpper();

        if (verifiedCallsign != m_profile) {
            m_token.clear();
            resetState();
            setStatus(tr("Pager profile mismatch"));
            return;
        }

        m_verified = true;

        m_sendTgs = result.value("send_tgs").toArray().toVariantList();
        m_forwardBridges =
            result.value("forward_bridges").toArray().toVariantList();
        m_receiveTgs = result.value("receive_tgs").toArray().toVariantList();

        emit optionsChanged();

        setStatus(tr("Pager connected"));

        scheduleSync(true);
        enqueue({{"action", "inbox"}});
        enqueue({{"action", "outbox"}});

    } else if (action == "inbox") {
        const auto messages =
            result.value("messages").toArray().toVariantList();

        if (messages != m_inbox) {
            m_inbox = messages;
            emit inboxChanged();
        }

    } else if (action == "outbox") {
        const auto messages =
            result.value("messages").toArray().toVariantList();

        if (messages != m_outbox) {
            m_outbox = messages;
            emit outboxChanged();
        }

    } else if (action == "recipient_status") {
        const QString id = job.value("message_id").toString();

        if (id != m_recipientStatusMessageId)
            return;

        m_recipientStatusBusy = false;

        if (result.value("message_id").toString() != id ||
            !result.value("recipients").isArray()) {
            m_recipientStatuses.clear();
            m_recipientStatusError = tr("Invalid Pager response");
        } else {
            m_recipientStatusError.clear();
            m_recipientStatuses =
                result.value("recipients").toArray().toVariantList();
        }

        emit recipientStatusesChanged();

    } else if (action == "online") {
        if (job.value("tg").toInt() != m_onlineTg)
            return;

        QStringList users;

        for (const auto &value : result.value("users").toArray())
            users.append(value.toString());

        if (users != m_onlineUsers) {
            m_onlineUsers = users;
            emit onlineUsersChanged();
        }

    } else if (action == "sync") {
        bool changed = false;

        for (const auto &value : result.value("messages").toArray()) {
            const QVariantMap message = value.toObject().toVariantMap();
            const QString id = message.value("message_id").toString();

            if (id.isEmpty())
                continue;

            for (qsizetype i = 0; i < m_inbox.size(); ++i) {
                if (m_inbox.at(i).toMap().value("message_id").toString() == id) {
                    m_inbox.removeAt(i);
                    break;
                }
            }

            m_inbox.prepend(message);
            changed = true;

            if (!m_seen.contains(id)) {
                m_seen.insert(id);
                emit messageReceived(message);
            }

            enqueue({
                {"action", "ack"},
                {"message_id", id},
                {"status", "delivered"}
            });
        }

        if (changed) {
            std::sort(m_inbox.begin(), m_inbox.end(),
                [](const QVariant &a, const QVariant &b) {
                    return a.toMap().value("message_id").toULongLong() >
                           b.toMap().value("message_id").toULongLong();
                });

            while (m_inbox.size() > 100)
                m_inbox.removeLast();

            emit inboxChanged();
        }

    } else if (action == "send") {
        m_pendingFingerprint.clear();
        m_pendingRequestId.clear();

        setSendBusy(false);
        setStatus(job.value("forward_to_bridge").toBool()
            ? tr("Sent to %1 recipient(s) · FRN queued")
                .arg(result.value("recipient_count").toInt())
            : tr("Sent to %1 recipient(s)")
                .arg(result.value("recipient_count").toInt()));

        emit sendFinished(true);

        enqueue({{"action", "outbox"}});
        scheduleSync();

    } else if (action == "ack") {
        if (job.value("status").toString() == "acknowledged")
            enqueue({{"action", "inbox"}});
    }
}
