#include "DigitalModeTxSource.h"

#include <opus.h>
#include <cmath>
#include <stdexcept>
#include <string>

namespace LatryDigital {

namespace {

constexpr int Rate = 16000;
constexpr int FrameSamples = 320;
constexpr int PaddingSamples = 4000;

void checkOpus(int rc)
{
    if (rc < 0)
        throw std::runtime_error(opus_strerror(rc));
}

}

struct DigitalModeTxSource::Impl {
    std::unique_ptr<::OpusEncoder, decltype(&opus_encoder_destroy)>
        encoder{nullptr, opus_encoder_destroy};

    std::vector<float> pcm;
    size_t offset = 0;
};

DigitalModeTxSource::DigitalModeTxSource(
    Mode mode, std::vector<float> pcm)
    : impl(std::make_unique<Impl>())
{
    if (pcm.empty() || pcm.size() > Rate * 60)
        throw std::invalid_argument("Invalid digital TX duration");

    for (float sample : pcm) {
        if (!std::isfinite(sample) || std::abs(sample) > 1.0f)
            throw std::invalid_argument("Invalid PCM sample");
    }

    int error = OPUS_OK;
    const bool sstv = mode == Mode::Robot36;

    impl->encoder.reset(opus_encoder_create(
        Rate, 1,
        sstv ? OPUS_APPLICATION_RESTRICTED_LOWDELAY
             : OPUS_APPLICATION_AUDIO,
        &error));

    checkOpus(error);

    if (!impl->encoder)
        throw std::runtime_error("Cannot create digital Opus encoder");

    auto* enc = impl->encoder.get();

    checkOpus(opus_encoder_ctl(enc,
        OPUS_SET_BITRATE(sstv ? 64000 : 48000)));

    checkOpus(opus_encoder_ctl(enc,
        OPUS_SET_MAX_BANDWIDTH(OPUS_BANDWIDTH_WIDEBAND)));

    checkOpus(opus_encoder_ctl(enc, OPUS_SET_SIGNAL(OPUS_SIGNAL_MUSIC)));
    checkOpus(opus_encoder_ctl(enc, OPUS_SET_VBR(1)));
    checkOpus(opus_encoder_ctl(enc, OPUS_SET_COMPLEXITY(10)));
    checkOpus(opus_encoder_ctl(enc, OPUS_SET_DTX(0)));
    checkOpus(opus_encoder_ctl(enc, OPUS_SET_LSB_DEPTH(16)));

    impl->pcm.assign(PaddingSamples, 0.0f);

    impl->pcm.insert(
        impl->pcm.end(), pcm.begin(), pcm.end());

    impl->pcm.resize(
        impl->pcm.size() + PaddingSamples, 0.0f);

    const size_t padded =
        ((impl->pcm.size() + FrameSamples - 1) / FrameSamples)
        * FrameSamples;

    impl->pcm.resize(padded, 0.0f);
}

DigitalModeTxSource::~DigitalModeTxSource() = default;

std::vector<uint8_t> DigitalModeTxSource::nextFrame()
{
    if (finished())
        return {};

    std::vector<uint8_t> packet(4000);

    const int n = opus_encode_float(
        impl->encoder.get(),
        impl->pcm.data() + impl->offset,
        FrameSamples,
        packet.data(),
        packet.size());

    checkOpus(n);

    packet.resize(n);
    impl->offset += FrameSamples;

    return packet;
}

bool DigitalModeTxSource::finished() const
{
    return impl->offset >= impl->pcm.size();
}

size_t DigitalModeTxSource::totalFrames() const
{
    return impl->pcm.size() / FrameSamples;
}

size_t DigitalModeTxSource::sentFrames() const
{
    return impl->offset / FrameSamples;
}

}
